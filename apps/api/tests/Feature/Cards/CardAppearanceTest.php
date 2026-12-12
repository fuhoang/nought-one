<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardAppearanceTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('appearances')]
    public function test_owner_can_create_and_update_supported_appearances(string $template, string $mode, string $accent): void
    {
        $user = User::factory()->create();
        $appearance = ['template_key' => $template, 'theme_settings' => ['mode' => $mode, 'accent' => $accent]];

        $response = $this->actingAs($user)->postJson('/api/v1/cards', [
            'slug' => 'my-card', 'display_name' => 'Alex', ...$appearance,
        ])->assertCreated()->assertJsonPath('data.theme_settings', $appearance['theme_settings']);
        $created = Card::findOrFail($response->json('data.id'));
        $this->assertSame($template, $created->template_key);
        $this->assertSame($appearance['theme_settings'], $created->theme_settings);

        $card = Card::factory()->for($user)->published()->create();
        $this->patchJson('/api/v1/cards/'.$card->id, $appearance)->assertOk();
        $this->assertSame($template, $card->refresh()->template_key);
        $this->assertSame($appearance['theme_settings'], $card->theme_settings);
        $this->getJson('/api/v1/public/cards/'.$card->slug)->assertOk()
            ->assertJsonPath('data.template_key', $template)
            ->assertJsonPath('data.theme_settings', $appearance['theme_settings']);
    }

    public static function appearances(): iterable
    {
        foreach (['minimal', 'centered', 'compact'] as $template) {
            foreach (['light', 'dark'] as $mode) {
                foreach (['neutral', 'slate', 'forest', 'navy'] as $accent) {
                    yield "$template/$mode/$accent" => [$template, $mode, $accent];
                }
            }
        }
    }

    #[DataProvider('invalidThemes')]
    public function test_invalid_appearance_is_rejected_without_partial_writes(mixed $theme, string $field): void
    {
        $card = Card::factory()->create(['theme_settings' => ['mode' => 'dark', 'accent' => 'navy']]);
        $this->actingAs($card->user);
        $original = $card->refresh()->getAttributes();
        $payload = ['display_name' => 'Must not save', 'theme_settings' => $theme];

        $this->postJson('/api/v1/cards', ['slug' => 'invalid-card', ...$payload])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseMissing('cards', ['slug' => 'invalid-card']);
        $this->patchJson('/api/v1/cards/'.$card->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($original, $card->refresh()->getAttributes());
    }

    public static function invalidThemes(): array
    {
        return [
            'string' => ['dark', 'theme_settings'],
            'list' => [['dark', 'forest'], 'theme_settings'],
            'empty' => [[], 'theme_settings'],
            'missing mode' => [['accent' => 'forest'], 'theme_settings'],
            'missing accent' => [['mode' => 'dark'], 'theme_settings'],
            'unknown key' => [['mode' => 'light', 'accent' => 'neutral', 'css' => 'url(https://example.com)'], 'theme_settings'],
            'unsupported mode' => [['mode' => 'system', 'accent' => 'neutral'], 'theme_settings.mode'],
            'CSS function' => [['mode' => 'light', 'accent' => 'rgb(255 0 0)'], 'theme_settings.accent'],
            'CSS declaration' => [['mode' => 'light', 'accent' => '#FF0000; opacity:0'], 'theme_settings.accent'],
            'short hex' => [['mode' => 'light', 'accent' => '#F00'], 'theme_settings.accent'],
            'hex with alpha' => [['mode' => 'light', 'accent' => '#FF0000FF'], 'theme_settings.accent'],
            'padded hex' => [['mode' => 'light', 'accent' => ' #FF0000 '], 'theme_settings.accent'],
            'nested hex' => [['mode' => 'light', 'accent' => ['#FF0000']], 'theme_settings.accent'],
            'nested mode' => [['mode' => ['dark'], 'accent' => 'neutral'], 'theme_settings.mode'],
            'null accent' => [['mode' => 'dark', 'accent' => null], 'theme_settings.accent'],
        ];
    }

    #[DataProvider('premiumCoverage')]
    public function test_premium_appearance_distinguishes_saved_preferences_from_public_access(string $state, bool $enabled, bool $eligible): void
    {
        config(['entitlements.enforcement_enabled' => $enabled]);
        $at = CarbonImmutable::parse('2026-12-10T00:00:00Z');
        $this->travelTo($at);
        $owner = User::factory()->create();
        if ($state !== 'free') {
            $coverage = [
                'coverage_starts_at' => $at->subMonth(),
                'paid_through_at' => in_array($state, ['grace', 'expired'], true) ? $at : $at->addDay(),
                ...match ($state) {
                    'grace' => ['failed_renewal_at' => $at, 'grace_until_at' => $at->addDays(7)],
                    'suspended', 'revoked' => [$state.'_at' => $at],
                    default => [],
                },
            ];
            $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill($coverage));
        }

        $card = Card::factory()->for($owner)->published()->create([
            'template_key' => 'editorial', 'theme_settings' => [
                'mode' => 'dark', 'accent' => '#246B8A',
                'qr' => ['foreground' => '#123456', 'background' => '#FFFFFF', 'include_logo' => true],
            ],
        ]);
        $ownerPath = '/api/v1/cards/'.$card->id;
        $publicPath = '/api/v1/public/cards/'.$card->slug;
        $this->actingAs($owner)->getJson($ownerPath)->assertOk()
            ->assertJsonPath('data.can_use_premium_appearance', $eligible)
            ->assertJsonPath('data.template_key', 'editorial')
            ->assertJsonPath('data.theme_settings.accent', '#246B8A')
            ->assertJsonMissingPath('data.theme_settings.qr')
            ->assertJsonPath('data.qr_settings.foreground', '#123456')
            ->assertJsonPath('data.effective_qr_settings.foreground', $eligible ? '#123456' : '#000000')
            ->assertJsonPath('data.effective_appearance.template_key', $eligible ? 'editorial' : 'minimal');
        $this->getJson($publicPath)->assertOk()
            ->assertJsonPath('data.template_key', $eligible ? 'editorial' : 'minimal')
            ->assertJsonPath('data.theme_settings.mode', 'dark')
            ->assertJsonPath('data.theme_settings.accent', $eligible ? '#246B8A' : 'neutral')
            ->assertJsonPath('data.qr_settings.include_logo', $eligible)
            ->assertJsonPath('data.qr_settings.foreground', $eligible ? '#123456' : '#000000')
            ->assertJsonMissingPath('data.effective_appearance');

        $change = [
            'template_key' => 'signature', 'theme_settings' => ['mode' => 'light', 'accent' => '#aBcDeF'],
            'qr_settings' => ['foreground' => '#182a42', 'background' => '#ffffff', 'include_logo' => false],
        ];
        $create = $this->postJson('/api/v1/cards', ['slug' => 'premium-card', 'display_name' => 'Alex', ...$change]);
        $write = $this->patchJson($ownerPath, $change);
        if ($eligible) {
            $create->assertCreated()->assertJsonPath('data.effective_appearance.theme_settings.accent', '#ABCDEF');
            $write->assertOk()->assertJsonPath('data.theme_settings.accent', '#ABCDEF')
                ->assertJsonPath('data.qr_settings.foreground', '#182A42');
            $this->getJson($publicPath)->assertOk()->assertJsonPath('data.template_key', 'signature');
            $this->putJson($ownerPath.'/archive')->assertOk()->assertJsonPath('data.template_key', 'signature');
            $this->getJson($publicPath)->assertNotFound();
            $this->deleteJson($ownerPath.'/archive')->assertOk();
            $this->getJson($publicPath)->assertOk()->assertJsonPath('data.theme_settings.accent', '#ABCDEF');
            $this->patchJson($ownerPath, ['is_published' => false])->assertOk();
            $this->getJson($publicPath)->assertNotFound();
        } else {
            $create->assertUnprocessable()->assertJsonValidationErrors(['template_key', 'theme_settings.accent']);
            $write->assertUnprocessable()->assertJsonValidationErrors(['template_key', 'theme_settings.accent']);
            $this->patchJson($ownerPath, ['qr_settings' => $change['qr_settings']])
                ->assertUnprocessable()->assertJsonValidationErrors('qr_settings');
            $this->patchJson($ownerPath, ['bio' => 'Unrelated edit'])->assertOk();
            $this->assertSame('editorial', $card->refresh()->template_key);
            $this->assertSame('#246B8A', $card->theme_settings['accent']);

            config(['entitlements.enforcement_enabled' => true]);
            $owner->accountEntitlement()->delete();
            $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill([
                'coverage_starts_at' => $at->subDay(), 'paid_through_at' => $at->addDay(),
            ]));
            $this->getJson($publicPath)->assertOk()
                ->assertJsonPath('data.template_key', 'editorial')
                ->assertJsonPath('data.qr_settings.foreground', '#123456')
                ->assertJsonPath('data.theme_settings.accent', '#246B8A');
        }
    }

    public function test_qr_validation_and_owner_isolation_preserve_existing_preferences(): void
    {
        $saved = ['foreground' => '#123456', 'background' => '#FFFFFF', 'include_logo' => true];
        $card = Card::factory()->published()->create(['theme_settings' => ['qr' => $saved]]);
        $path = '/api/v1/cards/'.$card->id;
        $payload = ['qr_settings' => $saved];
        $this->patchJson($path, $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson($path, $payload)->assertNotFound();
        $this->actingAs($card->user);

        foreach ([
            ['foreground' => '#fff'],
            ['foreground' => ' #123456'],
            ['foreground' => 'var(--foreground)'],
            ['foreground' => '#FFFFFF', 'background' => '#000000'],
            ['foreground' => '#999999'],
            ['include_logo' => 'true'],
            ['logo_url' => 'https://example.com/logo.png'],
        ] as $invalid) {
            $this->patchJson($path, ['qr_settings' => [...$saved, ...$invalid]])->assertUnprocessable();
        }

        $this->patchJson($path, ['theme_settings' => null])->assertOk()
            ->assertJsonPath('data.theme_settings', null)
            ->assertJsonPath('data.qr_settings', $saved)
            ->assertJsonPath('data.effective_qr_settings.include_logo', false);
    }

    public static function premiumCoverage(): iterable
    {
        yield 'disabled paid Pro' => ['pro', false, false];
        yield 'Free' => ['free', true, false];
        yield 'paid Pro' => ['pro', true, true];
        yield 'renewal grace' => ['grace', true, true];
        yield 'expired' => ['expired', true, false];
        yield 'suspended' => ['suspended', true, false];
        yield 'revoked' => ['revoked', true, false];
    }

    public function test_omission_preserves_appearance_and_null_resets_only_theme(): void
    {
        $card = Card::factory()->create(['template_key' => 'centered', 'theme_settings' => ['mode' => 'dark', 'accent' => 'forest']]);
        $this->actingAs($card->user)->patchJson('/api/v1/cards/'.$card->id, ['bio' => 'New bio'])
            ->assertOk()->assertJsonPath('data.theme_settings', ['mode' => 'dark', 'accent' => 'forest']);
        $this->assertSame('centered', $card->refresh()->template_key);
        $this->assertSame(['mode' => 'dark', 'accent' => 'forest'], $card->theme_settings);

        $this->patchJson('/api/v1/cards/'.$card->id, ['theme_settings' => null])
            ->assertOk()->assertJsonPath('data.theme_settings', null);
        $this->assertNull($card->refresh()->theme_settings);
        $this->assertSame('centered', $card->template_key);
        $this->assertSame('New bio', $card->bio);
    }

    public function test_public_projection_defaults_legacy_values_and_never_exposes_unknown_keys(): void
    {
        $card = Card::factory()->published()->create(['theme_settings' => [
            'mode' => ['invalid'], 'accent' => 'forest', 'private_future_setting' => 'secret',
        ]]);

        $this->getJson('/api/v1/public/cards/'.$card->slug)->assertOk()
            ->assertJsonPath('data.theme_settings', ['mode' => 'light', 'accent' => 'forest'])
            ->assertJsonMissing(['private_future_setting' => 'secret']);
        $this->assertSame('secret', $card->refresh()->theme_settings['private_future_setting']);
    }

    public function test_appearance_remains_owned_and_draft_public_access_stays_denied(): void
    {
        $card = Card::factory()->create();
        $payload = ['template_key' => 'compact', 'theme_settings' => ['mode' => 'dark', 'accent' => 'slate']];
        $this->patchJson('/api/v1/cards/'.$card->id, $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson('/api/v1/cards/'.$card->id, $payload)->assertNotFound();
        $this->assertNull($card->refresh()->theme_settings);
        $this->actingAs($card->user)->patchJson('/api/v1/cards/'.$card->id, $payload)->assertOk();
        $this->getJson('/api/v1/public/cards/'.$card->slug)->assertNotFound();
    }
}
