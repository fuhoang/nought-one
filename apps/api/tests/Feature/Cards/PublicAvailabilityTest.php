<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\CardAsset;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_CARDS = '/api/v1/public/cards/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    #[DataProvider('expiryCases')]
    public function test_public_endpoints_respect_expiry_without_writing_archive_state(string $mode): void
    {
        config(['entitlements.enforcement_enabled' => true, 'cors.allowed_origins' => ['http://localhost:3000']]);
        $boundary = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $before = $boundary->subMicrosecond();
        $this->travelTo($before);
        $owner = User::factory()->create();
        [$first, $second, $retained, $excess] = Card::factory()->for($owner)->published()->count(4)->sequence(
            ['created_at' => $boundary->subDays(4)],
            ['created_at' => $boundary->subDays(3)],
            ['created_at' => $boundary->subDays(2)],
            ['created_at' => $boundary->subDay()],
        )->create()->all();

        $paid = ['coverage_starts_at' => $boundary->subMonth(), 'paid_through_at' => $boundary];
        $state = match ($mode) {
            'grace' => [...$paid, 'paid_through_at' => $boundary->subDays(7),
                'failed_renewal_at' => $boundary->subDays(7), 'grace_until_at' => $boundary],
            'notice' => ['transition_starts_at' => $boundary->subDays(30), 'transition_expires_at' => $boundary],
            'suspended', 'revoked' => [...$paid, 'paid_through_at' => $boundary->addDay()],
            default => $paid,
        };
        $coverage = (new AccountEntitlement)->forceFill($state);
        $owner->accountEntitlement()->save($coverage);
        $availability = app(CardAvailability::class);
        $availability->saveSelection($owner, [$retained->id]);
        $asset = $this->makePublicAsset($excess);
        $path = self::PUBLIC_CARDS.$excess->slug;
        $event = ['event_type' => 'view'];
        $headers = ['Origin' => 'http://localhost:3000'];

        $this->getJson($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonMissingPath('data.coverage_snapshot')->assertJsonMissingPath('data.retention_snapshot');
        $this->get($path.'/assets/'.$asset->id)->assertOk();
        $this->postJson($path.'/events', $event, $headers)->assertNoContent();

        $this->travelTo($boundary);
        if (in_array($mode, ['suspended', 'revoked'], true)) {
            $availability->mutate($owner, fn () => $coverage->forceFill([$mode.'_at' => $boundary])->save());
        }

        $this->getJson($path)->assertNotFound()->assertExactJson(['message' => 'Card unavailable.'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->head($path)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($path.'/assets/'.$asset->id)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($path.'/events', $event, $headers)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($path.'/events', ['event_type' => 'link_click'], $headers)->assertNotFound();
        $this->getJson(self::PUBLIC_CARDS.$first->slug)->assertOk();
        $this->getJson(self::PUBLIC_CARDS.$second->slug)->assertNotFound();
        $this->getJson(self::PUBLIC_CARDS.$retained->slug)->assertOk();
        $this->assertSame(4, $owner->cards()->whereNull('archived_at')->count());
        $this->assertSame(1, $excess->events()->count());
        $this->assertDatabaseHas('card_retention_selections', ['user_id' => $owner->id, 'slot' => 1, 'card_id' => $retained->id]);

        $this->assertSame(2, $availability->reconcile($owner));
        $this->getJson($path)->assertNotFound();
        $coverage->forceFill([
            'coverage_starts_at' => $boundary, 'paid_through_at' => $boundary->addMonth(),
            'failed_renewal_at' => null, 'grace_until_at' => null, 'suspended_at' => null, 'revoked_at' => null,
        ])->save();
        $this->getJson($path)->assertNotFound();
        $availability->restore($owner, $excess->id);
        $this->getJson($path)->assertOk();
    }

    public static function expiryCases(): array
    {
        return [['paid'], ['grace'], ['notice'], ['suspended'], ['revoked']];
    }

    public function test_explicit_archive_is_unavailable_without_enforcement_but_owner_access_is_preserved(): void
    {
        $this->assertFalse(config('entitlements.enforcement_enabled'));
        $card = Card::factory()->published()->create();
        $draft = Card::factory()->for($card->user)->create();
        $asset = $this->makePublicAsset($card);
        $path = self::PUBLIC_CARDS.$card->slug;
        $private = '/api/v1/cards/'.$card->id;

        $this->getJson($path)->assertOk();
        $this->get(self::PUBLIC_CARDS.Card::factory()->published()->create()->slug.'/assets/'.$asset->id)->assertNotFound();
        $this->actingAs($card->user)->putJson($private.'/archive')->assertOk()
            ->assertJsonPath('data.assets.0.id', $asset->id);
        $this->getJson($path)->assertNotFound()->assertExactJson(['message' => 'Card unavailable.']);
        $this->get($path.'/assets/'.$asset->id)->assertNotFound();
        $this->getJson($private)->assertOk();
        $this->getJson($private.'/analytics')->assertOk();
        $this->get($private.'/assets/'.$asset->id.'/content')->assertOk();
        $this->patchJson($private, ['display_name' => 'Owner edited archive'])->assertOk();
        $this->postJson($private.'/links', ['type' => 'website', 'label' => 'Website', 'url' => 'https://example.com'])->assertCreated();

        $this->actingAs(User::factory()->create())->getJson($private)->assertNotFound();
        $this->get($private.'/assets/'.$asset->id.'/content')->assertNotFound();
        $this->actingAs($card->user)->deleteJson($private.'/archive')->assertOk()
            ->assertJsonPath('data.assets.0.id', $asset->id)
            ->assertJsonPath('data.links.0.label', 'Website');
        $this->getJson($path)->assertOk();
        $draftArchive = '/api/v1/cards/'.$draft->id.'/archive';
        $this->putJson($draftArchive)->assertOk();
        $this->deleteJson($draftArchive)->assertOk();
        $this->getJson(self::PUBLIC_CARDS.$draft->slug)->assertNotFound()->assertExactJson(['message' => 'Card unavailable.']);
        $this->actingAs($card->user)->deleteJson($private)->assertNoContent();
        $this->getJson($path)->assertNotFound()->assertExactJson(['message' => 'Card unavailable.']);
    }

    public function test_customer_swap_updates_public_availability_without_changing_private_card_data(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $outgoing = Card::factory()->published()->create(['theme_settings' => ['mode' => 'dark', 'accent' => 'blue']]);
        $incoming = Card::factory()->for($outgoing->user)->published()->create(['archived_at' => now()]);
        $outgoingAsset = $this->makePublicAsset($outgoing);
        $incomingAsset = $this->makePublicAsset($incoming);
        $outgoingPath = self::PUBLIC_CARDS.$outgoing->slug;
        $incomingPath = self::PUBLIC_CARDS.$incoming->slug;
        $event = ['event_type' => 'view'];
        $headers = ['Origin' => 'http://localhost:3000'];
        $this->postJson($outgoingPath.'/events', $event, $headers)->assertNoContent();
        $this->getJson($incomingPath)->assertNotFound();
        $this->actingAs($outgoing->user)->postJson('/api/v1/cards/'.$outgoing->id.'/links', [
            'type' => 'website', 'label' => 'Website', 'url' => 'https://example.com',
        ])->assertCreated();
        app(CardAvailability::class)->saveSelection($outgoing->user, [$outgoing->id]);

        $this->postJson('/api/v1/cards/swap', ['archive_card_id' => $outgoing->id, 'restore_card_id' => $incoming->id])
            ->assertOk()
            ->assertJsonPath('data.archived_card.slug', $outgoing->slug)
            ->assertJsonPath('data.archived_card.is_published', true)
            ->assertJsonPath('data.archived_card.theme_settings', $outgoing->theme_settings)
            ->assertJsonPath('data.archived_card.assets.0.id', $outgoingAsset->id)
            ->assertJsonPath('data.archived_card.links.0.label', 'Website')
            ->assertJsonPath('data.restored_card.assets.0.id', $incomingAsset->id);

        $this->getJson($outgoingPath)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($outgoingPath.'/assets/'.$outgoingAsset->id)->assertNotFound();
        $this->postJson($outgoingPath.'/events', $event, $headers)->assertNotFound();
        $this->getJson($incomingPath)->assertOk();
        $this->get($incomingPath.'/assets/'.$incomingAsset->id)->assertOk();
        $this->postJson($incomingPath.'/events', $event, $headers)->assertNoContent();
        $this->getJson('/api/v1/cards/'.$outgoing->id.'/analytics')->assertOk();
        $this->assertSame(1, $outgoing->events()->count());
        $this->assertDatabaseHas('card_retention_selections', ['slot' => 1, 'card_id' => $outgoing->id]);
    }

    private function makePublicAsset(Card $card): CardAsset
    {
        Storage::fake('card_assets')->put('test/avatar.png', 'asset bytes');

        return $card->assets()->create([
            'type' => 'avatar', 'disk' => 'card_assets', 'storage_key' => 'test/avatar.png',
            'mime_type' => 'image/png', 'file_size' => 11,
        ]);
    }
}
