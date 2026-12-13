<?php

namespace Tests\Feature\Console;

use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AccountTransitionInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'accounts:transition-inventory';

    private CarbonImmutable $at;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->at = CarbonImmutable::now('UTC');
        config(['entitlements.enforcement_enabled' => false]);
    }

    public function test_empty_database_and_console_output(): void
    {
        $report = $this->inventory();

        $this->assertFalse($report['enforcement_enabled']);
        $this->assertSame($this->at->toISOString(), $report['as_of_utc']);
        $this->assertSame('testing', $report['environment']);
        $this->assertSame([0], array_values(array_unique($report['counts'])));
        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Read-only.')
            ->expectsOutputToContain('accounts_total')
            ->assertSuccessful();
    }

    public function test_coverage_and_transition_classifications_use_existing_utc_semantics(): void
    {
        $paid = ['coverage_starts_at' => $this->at->subMonth(), 'paid_through_at' => $this->at->addDay()];
        $expired = [...$paid, 'paid_through_at' => $this->at->subDays(7)];
        $grace = [...$paid, 'paid_through_at' => $this->at, 'failed_renewal_at' => $this->at,
            'grace_until_at' => $this->at->addDays(7)];
        User::factory()->create();
        $this->coverage([]);
        $this->coverage([...$paid, 'transition_starts_at' => $this->at,
            'transition_expires_at' => $this->at->addDay()]);
        $this->coverage($grace);
        $this->coverage($expired);
        $this->coverage([...$expired, 'failed_renewal_at' => $expired['paid_through_at'],
            'grace_until_at' => $this->at, 'transition_starts_at' => $this->at->subDay(),
            'transition_expires_at' => $this->at]);
        $this->coverage(['coverage_starts_at' => $this->at->addDay(), 'paid_through_at' => $this->at->addMonth(),
            'transition_starts_at' => $this->at->addDay(), 'transition_expires_at' => $this->at->addMonth()]);
        $this->coverage([...$paid, 'suspended_at' => $this->at]);
        $this->coverage([...$grace, 'revoked_at' => $this->at]);

        $this->assertCounts([
            'accounts_total' => 9, 'plan_free' => 7, 'plan_pro' => 2,
            'coverage_missing' => 1, 'coverage_none' => 1, 'coverage_paid' => 1, 'coverage_grace' => 1,
            'coverage_future' => 1, 'coverage_expired' => 2, 'coverage_suspended' => 1, 'coverage_revoked' => 1,
            'coverage_invalid' => 0, 'transition_none' => 6, 'transition_scheduled' => 1,
            'transition_active' => 1, 'transition_expired' => 1,
        ], $this->inventory());
    }

    public function test_physical_totals_advisory_exposure_and_retention_are_repeatable_and_read_only(): void
    {
        $owner = User::factory()->create();
        $cards = Card::factory()->for($owner)->published()->count(4)->create();
        $archived = Card::factory()->for($owner)->published()->create(['archived_at' => $this->at]);
        $this->selectCard($owner, $cards[0], 1);

        $pro = $this->coverage(['coverage_starts_at' => $this->at->subDay(), 'paid_through_at' => $this->at->addDay()]);
        $proCard = Card::factory()->for($pro)->create();
        $this->selectCard($pro, $proCard, 2);
        $review = User::factory()->create();
        $reviewCard = Card::factory()->for($review)->create(['archived_at' => $this->at]);
        $this->selectCard($review, $reviewCard, 1);
        User::factory()->create();

        Mail::fake();
        Notification::fake();
        Bus::fake();
        Queue::fake();
        Http::fake();
        Http::preventStrayRequests();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $report = $this->inventory();
        $this->assertSame($report, $this->inventory());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select ', $query['query']);
        }
        $this->assertFalse($report['enforcement_enabled']);
        $this->assertCounts([
            'accounts_total' => 4, 'plan_free' => 3, 'plan_pro' => 1,
            'cards_total' => 7, 'cards_archived' => 2, 'cards_non_archived' => 5,
            'cards_published' => 5, 'cards_published_archived' => 1, 'cards_effectively_public' => 4,
            'accounts_above_creation_limit' => 1, 'accounts_above_non_archived_limit' => 1,
            'total_card_excess' => 3, 'non_archived_card_excess' => 2,
            'accounts_creation_restricted' => 0, 'accounts_with_effective_archive_overflow' => 0,
            'retention_none' => 1, 'retention_partial' => 1, 'retention_complete' => 1, 'retention_review' => 1,
            'accounts_with_preferences' => 3, 'saved_slots' => 3, 'unique_selected_cards' => 3,
            'missing_selected_cards' => 0, 'foreign_selected_cards' => 0, 'archived_selected_cards' => 1,
            'accounts_to_review' => 2,
        ], $report);
        $output = Artisan::output();
        foreach ([$owner->id, $owner->email, $archived->id, $archived->slug] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $output);
        }
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Bus::assertNothingDispatched();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_enforcement_respects_ranking_and_transition_without_archiving_cards(): void
    {
        config(['entitlements.enforcement_enabled' => true]);
        $owner = User::factory()->create();
        $preferredDraft = Card::factory()->for($owner)->create(['is_published' => false]);
        $this->selectCard($owner, $preferredDraft, 1);
        Card::factory()->for($owner)->published()->count(3)->create();

        $protected = $this->coverage(['transition_starts_at' => $this->at,
            'transition_expires_at' => $this->at->addDay()]);
        Card::factory()->for($protected)->published()->count(3)->create();

        $atLimit = User::factory()->create();
        Card::factory()->for($atLimit)->count(2)->create(['is_published' => false]);

        $this->assertCounts([
            'cards_total' => 9, 'cards_non_archived' => 9, 'cards_archived' => 0,
            'cards_published' => 6, 'cards_effectively_public' => 4,
            'accounts_above_creation_limit' => 2, 'accounts_above_non_archived_limit' => 2,
            'accounts_creation_restricted' => 3, 'accounts_with_effective_archive_overflow' => 1,
        ], $this->inventory());
        $this->assertSame(9, Card::query()->whereNull('archived_at')->count());
    }

    public function test_inventory_processes_multiple_account_batches_with_bounded_queries(): void
    {
        User::factory()->count(201)->create();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $report = $this->inventory();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        $this->assertCounts(['accounts_total' => 201, 'coverage_missing' => 201], $report);
    }

    private function coverage(array $attributes): User
    {
        $owner = User::factory()->create();
        $owner->accountEntitlement()->forceCreate($attributes);

        return $owner;
    }

    private function selectCard(User $owner, Card $card, int $slot): void
    {
        DB::table('card_retention_selections')->insert(['user_id' => $owner->id, 'card_id' => $card->id, 'slot' => $slot]);
    }

    private function inventory(): array
    {
        $this->assertSame(0, Artisan::call(self::COMMAND, ['--json' => true]));

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertCounts(array $expected, array $report): void
    {
        foreach ($expected as $metric => $count) {
            $this->assertSame($count, $report['counts'][$metric], $metric);
        }
    }
}
