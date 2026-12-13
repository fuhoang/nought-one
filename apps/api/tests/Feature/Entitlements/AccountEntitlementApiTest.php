<?php

namespace Tests\Feature\Entitlements;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountEntitlementApiTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/me/entitlements';

    public function test_entitlements_require_a_current_session(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $owner = User::factory()->create(['auth_version' => 1]);
        $this->actingAs($owner, 'web')->withSession(['auth_version' => 0])
            ->withHeader('Origin', config('app.frontend_url'))
            ->getJson(self::PATH)->assertUnauthorized();
    }

    public function test_default_free_counts_are_unclamped_and_do_not_block_creation_when_disabled(): void
    {
        $user = User::factory()->create();
        $foreignCard = Card::factory()->published()->create();
        $cards = Card::factory()->for($user)->count(3)->create();
        app(CardAvailability::class)->archive($user, $cards[0]->id);

        $response = $this->actingAs($user)->getJson(self::PATH.'?user_id='.$foreignCard->user_id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.plan', 'free')->assertJsonPath('data.enforcement_enabled', false)
            ->assertJsonPath('data.cards', [
                'total' => 3, 'non_archived' => 2, 'archived' => 1, 'creation_limit' => 2,
                'non_archived_limit' => 2, 'can_create' => true,
            ])
            ->assertJsonPath('data.transition', ['status' => 'none', 'expires_at' => null])
            ->assertJsonPath('data.features.public_profiles', true)
            ->assertJsonPath('data.features.standard_analytics', true)
            ->assertJsonPath('data.features.dashboard_transition_notices', false)
            ->assertDontSee($foreignCard->user_id);
        $this->assertSame(['plan', 'enforcement_enabled', 'cards', 'transition', 'features'], array_keys($response->json('data')));
        $this->assertDatabaseCount('account_entitlements', 0);
    }

    #[DataProvider('noticeCases')]
    public function test_transition_notice_uses_the_recorded_window_without_applying_it(
        bool $enabled, bool $enforcement, int $hoursFromStart, ?string $accessBlock, bool $visible,
    ): void {
        config([
            'entitlements.dashboard_transition_notices_enabled' => $enabled,
            'entitlements.enforcement_enabled' => $enforcement,
        ]);
        $start = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $this->travelTo($start->addHours($hoursFromStart));
        $user = User::factory()->create();
        Card::factory()->for($user)->count(3)->create();
        $coverage = new AccountEntitlement;
        $user->accountEntitlement()->save($coverage->forceFill([
            'transition_starts_at' => $start,
            'transition_expires_at' => $start->addHours(48),
            ...($accessBlock ? [$accessBlock => $start] : []),
        ]));
        $coverage->refresh();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        $response = $this->actingAs($user)->getJson(self::PATH)->assertOk()
            ->assertJsonPath('data.enforcement_enabled', $enforcement)
            ->assertJsonPath('data.features.dashboard_transition_notices', $enabled);

        if ($visible) {
            $response->assertJsonPath('data.transition.notice_starts_at', '2026-12-06T00:00:00.000000Z')
                ->assertJsonPath('data.transition.expires_at', '2026-12-08T00:00:00.000000Z');
        } else {
            $response->assertJsonMissingPath('data.transition.notice_starts_at');
        }
        $this->assertSame($coverage->getRawOriginal(), $coverage->fresh()->getRawOriginal());
        $this->assertSame(3, $user->cards()->whereNull('archived_at')->count());
        $this->assertDatabaseCount('card_retention_selections', 0);
        $this->assertDatabaseCount('billing_events', 0);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public static function noticeCases(): array
    {
        return [
            'feature off' => [false, true, 0, null, false],
            'approved advance notice' => [true, false, -1, null, true],
            'scheduled with enforcement' => [true, true, -1, null, true],
            'start' => [true, true, 0, null, true],
            'active without enforcement' => [true, false, 0, null, false],
            'expired' => [true, true, 48, null, true],
            'expired without enforcement' => [true, false, 48, null, false],
            'suspended' => [true, true, 0, 'suspended_at', false],
            'revoked' => [true, true, 0, 'revoked_at', false],
        ];
    }

    #[DataProvider('capacityCases')]
    public function test_effective_capacity_uses_current_entitlement_and_transition(string $state, string $plan, int $count, int $active, bool $canCreate): void
    {
        config(['entitlements.enforcement_enabled' => true, 'entitlements.dashboard_transition_notices_enabled' => true]);
        $boundary = CarbonImmutable::parse('2026-12-06T00:00:00Z');
        $this->travelTo($state === 'grace expiry' ? $boundary->addDays(7) : $boundary);
        $user = User::factory()->create();
        Card::factory()->for($user)->count($count)->create();

        $paid = ['coverage_starts_at' => $boundary->subMonth(), 'paid_through_at' => $boundary];
        $attributes = match ($state) {
            'free' => null,
            'pro', 'suspended', 'revoked' => [...$paid, 'paid_through_at' => $boundary->addDay()],
            'grace', 'grace expiry' => [...$paid, 'failed_renewal_at' => $boundary, 'grace_until_at' => $boundary->addDays(7)],
            'transition' => ['transition_starts_at' => $boundary->subDays(29), 'transition_expires_at' => $boundary->addDay()],
            'transition expiry' => ['transition_starts_at' => $boundary->subDays(30), 'transition_expires_at' => $boundary],
            default => $paid,
        };

        if ($attributes !== null) {
            if (in_array($state, ['suspended', 'revoked'], true)) {
                $attributes[$state.'_at'] = $boundary;
            }
            $user->accountEntitlement()->save((new AccountEntitlement)->forceFill($attributes));
        }

        $this->actingAs($user);
        DB::enableQueryLog();
        $response = $this->getJson(self::PATH);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('select', $queries[0]['query']);

        $limit = $plan === 'pro' ? 10 : 2;
        $response->assertOk()->assertJsonPath('data.plan', $plan)->assertJsonPath('data.enforcement_enabled', true)
            ->assertJsonPath('data.cards', [
                'total' => $count, 'non_archived' => $active, 'archived' => $count - $active,
                'creation_limit' => $limit, 'non_archived_limit' => $limit, 'can_create' => $canCreate,
            ])
            ->assertJsonPath('data.transition.status', match ($state) {
                'transition' => 'active', 'transition expiry' => 'expired', default => 'none',
            })
            ->assertJsonPath('data.transition.expires_at', match ($state) {
                'transition' => $boundary->addDay()->toISOString(),
                'transition expiry' => $boundary->toISOString(),
                default => null,
            })
            ->assertJsonPath('data.features.premium_templates', $plan === 'pro')
            ->assertJsonPath('data.features.custom_accent', $plan === 'pro')
            ->assertJsonPath('data.features.extended_analytics', $plan === 'pro')
            ->assertJsonPath('data.features.individual_link_performance', $plan === 'pro')
            ->assertJsonMissingPath('data.paid_through_at');
        if (! in_array($state, ['transition', 'transition expiry'], true)) {
            $response->assertJsonMissingPath('data.transition.notice_starts_at');
        }
        $this->assertSame($count, $user->cards()->whereNull('archived_at')->count());
    }

    public static function capacityCases(): array
    {
        return [
            ['free', 'free', 1, 1, true],
            ['free', 'free', 2, 2, false],
            ['pro', 'pro', 9, 9, true],
            ['pro', 'pro', 10, 10, false],
            ['expired', 'free', 4, 2, false],
            ['grace', 'pro', 4, 4, true],
            ['grace expiry', 'free', 4, 2, false],
            ['suspended', 'free', 4, 2, false],
            ['revoked', 'free', 4, 2, false],
            ['transition', 'free', 4, 4, false],
            ['transition expiry', 'free', 4, 2, false],
        ];
    }

    public function test_private_archive_flags_share_the_public_retention_order_without_exposing_internal_state(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $user = User::factory()->create();
        $at = CarbonImmutable::now('UTC');
        $user->accountEntitlement()->save((new AccountEntitlement)->forceFill([
            'coverage_starts_at' => $at->subMonth(), 'paid_through_at' => $at->addDay(),
        ]));
        $first = Card::factory()->for($user)->published()->create(['created_at' => $at->subDays(4)]);
        $excess = Card::factory()->for($user)->published()->create(['created_at' => $at->subDays(3)]);
        $selectedDraft = Card::factory()->for($user)->create();
        $persistedArchive = Card::factory()->for($user)->published()->create();
        $availability = app(CardAvailability::class);
        $availability->saveSelection($user, [$selectedDraft->id]);
        $availability->archive($user, $persistedArchive->id);
        $this->travelTo($at->addDay());

        $this->actingAs($user);
        $this->getJson(self::PATH)->assertJsonPath('data.cards.non_archived', 2)->assertJsonPath('data.cards.archived', 2);
        DB::enableQueryLog();
        $list = $this->getJson('/api/v1/cards')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(1, $queries); // Count, page and owner availability share one PostgreSQL snapshot.
        $cards = collect($list->json('data'))->keyBy('id');
        $this->assertFalse($cards[$first->id]['effective_archived']);
        $this->assertFalse($cards[$selectedDraft->id]['effective_archived']);
        $this->assertFalse($cards[$selectedDraft->id]['is_published']);
        $this->assertNotNull($cards[$persistedArchive->id]['archived_at']);
        $this->assertTrue($cards[$persistedArchive->id]['effective_archived']);
        $this->getJson('/api/v1/cards/'.$excess->id)
            ->assertJsonPath('data.is_published', true)
            ->assertJsonPath('data.effective_archived', true)->assertJsonPath('data.archived_at', null);
        $this->assertNull($excess->fresh()->archived_at);
        $this->assertDatabaseHas('card_retention_selections', ['user_id' => $user->id, 'card_id' => $selectedDraft->id]);
        $this->getJson('/api/v1/public/cards/'.$first->slug)->assertOk()
            ->assertJsonMissingPath('data.effective_archived')->assertJsonMissingPath('data.archived_at');

        $this->actingAs(User::factory()->create())->getJson('/api/v1/cards/'.$excess->id)->assertNotFound();
    }
}
