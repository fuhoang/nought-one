<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CardBrandingTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('coverageStates')]
    public function test_public_branding_uses_current_coverage(bool $enforced, string $state, bool $eligible): void
    {
        config(['entitlements.enforcement_enabled' => $enforced]);
        $now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $this->travelTo($now);
        $card = Card::factory()->published()->create();
        if ($state !== 'free') {
            $end = in_array($state, ['expired', 'grace'], true) ? $now->subDay() : $now->addDay();
            $card->user->accountEntitlement()->save((new AccountEntitlement)->forceFill([
                'coverage_starts_at' => $now->subMonth(),
                'paid_through_at' => $end,
                'failed_renewal_at' => $state === 'grace' ? $end : null,
                'grace_until_at' => $state === 'grace' ? $end->addDays(7) : null,
                'suspended_at' => $state === 'suspended' ? $now : null,
                'revoked_at' => $state === 'revoked' ? $now : null,
            ]));
        }
        $public = '/api/v1/public/cards/'.$card->slug;
        $owner = '/api/v1/cards/'.$card->id;
        $this->getJson($public)->assertOk()->assertJsonPath('data.show_promotional_branding', true);

        $this->actingAs($card->user)->patchJson($owner, [
            'remove_promotional_branding' => true,
            'can_remove_promotional_branding' => true,
            'show_promotional_branding' => false,
        ])->assertOk()
            ->assertJsonPath('data.remove_promotional_branding', true)
            ->assertJsonPath('data.can_remove_promotional_branding', $eligible)
            ->assertJsonPath('data.show_promotional_branding', ! $eligible);

        $this->getJson($public)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.show_promotional_branding', ! $eligible)
            ->assertJsonMissingPath('data.remove_promotional_branding')
            ->assertJsonMissingPath('data.can_remove_promotional_branding');
    }

    public static function coverageStates(): array
    {
        return [
            'free' => [true, 'free', false],
            'paid Pro' => [true, 'paid', true],
            'disabled for paid Pro' => [false, 'paid', false],
            'expired' => [true, 'expired', false],
            'suspended' => [true, 'suspended', false],
            'revoked' => [true, 'revoked', false],
            'failed renewal grace' => [true, 'grace', true],
        ];
    }

    public function test_preference_survives_expiry_and_requalification(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $this->travelTo($now);
        $card = Card::factory()->published()->create(['remove_promotional_branding' => true]);
        $coverage = $card->user->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'coverage_starts_at' => $now->subMonth(),
            'paid_through_at' => $now->addDay(),
        ]));
        $public = '/api/v1/public/cards/'.$card->slug;
        $owner = '/api/v1/cards/'.$card->id;
        $this->getJson($public)->assertJsonPath('data.show_promotional_branding', false);

        $this->travelTo($now->addDay());
        $this->getJson($public)->assertJsonPath('data.show_promotional_branding', true);
        $this->actingAs($card->user)->patchJson($owner, ['bio' => 'Edited while Free'])
            ->assertOk()->assertJsonPath('data.remove_promotional_branding', true);

        $coverage->forceFill(['paid_through_at' => $now->addMonth()])->save();
        $this->getJson($public)->assertJsonPath('data.show_promotional_branding', false);
        $this->patchJson($owner, ['remove_promotional_branding' => false])->assertOk();
        $this->getJson($public)->assertJsonPath('data.show_promotional_branding', true);
    }

    public function test_preference_updates_require_owner_valid_boolean_and_csrf(): void
    {
        $card = Card::factory()->create();
        $path = '/api/v1/cards/'.$card->id;
        $payload = ['remove_promotional_branding' => true];

        $this->patchJson($path, $payload)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson($path, $payload)->assertNotFound();
        $this->actingAs($card->user);
        foreach (['true', 1, null, []] as $invalid) {
            $this->patchJson($path, ['remove_promotional_branding' => $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('remove_promotional_branding');
        }

        $this->app['env'] = 'local';
        $this->withHeader('Origin', 'http://localhost:3000')->patchJson($path, $payload)->assertStatus(419);
        $this->assertFalse($card->refresh()->remove_promotional_branding);
    }
}
