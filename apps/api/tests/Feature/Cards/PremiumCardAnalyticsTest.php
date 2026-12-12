<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\CardLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PremiumCardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['free', false])]
    #[TestWith(['pro', true])]
    #[TestWith(['grace', true])]
    #[TestWith(['expired', false])]
    #[TestWith(['grace-ended', false])]
    #[TestWith(['suspended', false])]
    #[TestWith(['revoked', false])]
    #[TestWith(['disabled', false])]
    public function test_reporting_uses_effective_access(string $state, bool $premium): void
    {
        $now = CarbonImmutable::parse('2026-12-12 12:00:00', 'UTC');
        $this->travelTo($now);
        config(['entitlements.enforcement_enabled' => $state !== 'disabled']);
        $card = Card::factory()->create();
        if ($state !== 'free') {
            $paidThrough = match ($state) {
                'grace', 'expired' => $now->subDay(),
                'grace-ended' => $now->subDays(7),
                default => $now->addDay(),
            };
            $eligibleForGrace = in_array($state, ['grace', 'grace-ended'], true);
            $this->coverage($card, [
                'paid_through_at' => $paidThrough,
                'failed_renewal_at' => $eligibleForGrace ? $paidThrough : null,
                'grace_until_at' => $eligibleForGrace ? $paidThrough->addDays(7) : null,
                'suspended_at' => $state === 'suspended' ? $now : null,
                'revoked_at' => $state === 'revoked' ? $now : null,
            ]);
        }
        $url = $this->reportUrl($card);
        $this->actingAs($card->user);
        $short = $this->getJson($url.'?days=30')->assertOk()->assertJsonCount(30, 'data.daily');
        if ($premium) {
            $short->assertJsonPath('data.available_periods', [7, 30, 90])->assertJsonStructure(['data' => ['link_performance']]);
            $this->getJson($url.'?days=90')->assertOk();
        } else {
            $short->assertJsonMissingPath('data.available_periods')->assertJsonMissingPath('data.link_performance');
            $this->getJson($url.'?days=90')->assertUnprocessable()->assertJsonValidationErrors('days');
        }
    }

    public function test_retained_utc_boundaries_and_link_history_survive_access_changes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-01 00:30:00', 'UTC')->setTimezone('America/Los_Angeles'));
        config(['entitlements.enforcement_enabled' => true]);
        $card = Card::factory()->create();
        $coverage = $this->coverage($card);
        $hidden = CardLink::factory()->for($card)->create(['is_visible' => false]);
        $deleted = CardLink::factory()->for($card)->create();
        $this->click($card, '2026-01-30 23:59:59', $hidden->id);
        $this->click($card, '2026-01-31 00:00:00', $hidden->id);
        $this->click($card, '2026-02-22 23:59:59', $deleted->id);
        $this->click($card, '2026-02-23 00:00:00', null);
        $this->click($card, '2026-03-01 23:59:59', $hidden->id);
        $this->click($card, '2026-03-02 00:00:00', $hidden->id);
        $deleted->delete();
        $card->forceFill(['archived_at' => now()])->save();

        $url = $this->reportUrl($card);
        $this->actingAs(User::factory()->create())->getJson($url.'?days=90')->assertNotFound();
        $this->actingAs($card->user)->getJson($url.'?days=90')->assertOk()
            ->assertJsonPath('data.period.from', '2025-12-02')
            ->assertJsonPath('data.period.to', '2026-03-01')
            ->assertJsonPath('data.available_from', '2026-01-31')
            ->assertJsonPath('data.daily.0.date', '2026-01-31')
            ->assertJsonCount(30, 'data.daily')
            ->assertJsonPath('data.totals.link_clicks', 4)
            ->assertJsonPath('data.link_performance.unattributed_clicks', 1)
            ->assertJsonPath('data.link_performance.removed_link_clicks', 1)
            ->assertJsonPath('data.link_performance.links', [[
                'id' => $hidden->id, 'label' => $hidden->label, 'is_visible' => false, 'clicks' => 2,
            ]]);
        $this->getJson($url.'?days=7')->assertOk()
            ->assertJsonPath('data.available_from', '2026-02-23')
            ->assertJsonPath('data.totals.link_clicks', 2);

        $coverage->forceFill(['revoked_at' => now()])->save();
        $this->getJson($url.'?days=90')->assertUnprocessable();
        $this->getJson($url.'?days=30')->assertOk()
            ->assertJsonPath('data.totals.link_clicks', 4)
            ->assertJsonMissingPath('data.link_performance');
        $this->assertSame(6, $card->events()->count());

        $this->artisan('analytics:cleanup')->assertSuccessful();
        $this->assertSame(5, $card->events()->count());
        $coverage->forceFill(['revoked_at' => null])->save();
        $this->getJson($url.'?days=90')->assertOk()
            ->assertJsonPath('data.totals.link_clicks', 4)
            ->assertJsonPath('data.link_performance.links.0.clicks', 2);
    }

    public function test_public_collection_only_attributes_visible_links_on_the_target_public_card(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:3000']]);
        $this->withHeader('Origin', 'http://localhost:3000');
        $card = Card::factory()->published()->create();
        $link = CardLink::factory()->for($card)->create(['is_visible' => true]);
        $sameOwner = Card::factory()->for($card->user)->create();
        $foreign = CardLink::factory()->create(['is_visible' => true]);
        $other = CardLink::factory()->for($sameOwner)->create(['is_visible' => true]);
        $path = '/api/v1/public/cards/'.$card->slug.'/events';
        $this->getJson('/api/v1/public/cards/'.$card->slug)->assertJsonPath('data.links.0.id', $link->id);

        $this->postJson($path, ['event_type' => 'link_click'])->assertNoContent();
        $click = ['event_type' => 'link_click', 'link_id' => $link->id];
        $this->postJson($path, $click)->assertNoContent();
        $this->postJson($path, ['event_type' => 'view', 'link_id' => $link->id])->assertUnprocessable();
        foreach ([$foreign, $other] as $wrongLink) {
            $this->postJson($path, [...$click, 'link_id' => $wrongLink->id])->assertUnprocessable();
        }
        $link->update(['is_visible' => false]);
        $this->postJson($path, $click)->assertUnprocessable();
        $link->update(['is_visible' => true]);
        $card->update(['is_published' => false]);
        $this->postJson($path, $click)->assertNotFound();
        $card->forceFill(['is_published' => true, 'archived_at' => now()])->save();
        $this->postJson($path, $click)->assertNotFound();
        $card->forceFill(['archived_at' => null])->save();
        $link->delete();
        $this->postJson($path, $click)->assertUnprocessable();
        $this->assertDatabaseCount('card_events', 2);
        $this->assertDatabaseHas('card_events', ['card_id' => $card->id, 'card_link_id' => $link->id]);
        $this->assertDatabaseHas('card_events', ['card_id' => $card->id, 'card_link_id' => null]);
    }

    public function test_additive_migration_and_rollback_preserve_legacy_aggregate_events(): void
    {
        $migration = require database_path('migrations/2026_12_12_000001_add_link_attribution_to_card_events_table.php');
        $card = Card::factory()->create();
        $migration->down();
        $old = $card->events()->create(['event_type' => 'link_click', 'source' => 'web']);

        $migration->up();
        $this->assertNull($old->fresh()->card_link_id);
        $legacyWriter = $card->events()->create(['event_type' => 'link_click', 'source' => 'web']);
        $this->assertNull($legacyWriter->fresh()->card_link_id);
        $link = CardLink::factory()->for($card)->create();
        $this->click($card, now('UTC')->toDateTimeString(), $link->id);

        $migration->down();
        $this->actingAs($card->user)->getJson($this->reportUrl($card))->assertOk()
            ->assertJsonPath('data.totals.link_clicks', 3);
        $migration->up();
        $this->assertSame(3, $card->events()->whereNull('card_link_id')->count());
    }

    private function coverage(Card $card, array $overrides = []): AccountEntitlement
    {
        $now = CarbonImmutable::now('UTC');

        return $card->user->accountEntitlement()->save((new AccountEntitlement)->forceFill($overrides + [
            'coverage_starts_at' => $now->subWeeks(2),
            'paid_through_at' => $now->addDay(),
        ]));
    }

    private function click(Card $card, string $timestamp, ?string $linkId): void
    {
        $card->events()->make(['event_type' => 'link_click'])->forceFill([
            'created_at' => $timestamp, 'card_link_id' => $linkId,
        ])->save();
    }

    private function reportUrl(Card $card): string
    {
        return '/api/v1/cards/'.$card->id.'/analytics';
    }
}
