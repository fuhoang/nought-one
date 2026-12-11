<?php

namespace Tests\Feature\Cards;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class CardQuotaConcurrencyTest extends TestCase
{
    // Fixtures must be committed before the separate HTTP kernels start.
    use DatabaseMigrations;

    /** @var list<Process> */
    private array $workers = [];

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        foreach ($this->workers as $worker) {
            $worker->stop(0);
        }

        parent::tearDown();
    }

    #[DataProvider('quotaBoundaries')]
    public function test_overlapping_requests_cannot_exceed_the_quota(bool $pro, int $limit): void
    {
        $user = User::factory()->create();
        Card::factory()->for($user)->count($limit - 1)->create();
        if ($pro) {
            $this->grantCoverage($user);
        }

        $this->lockOwner($user);
        $first = $this->startRequest($user, 'race-first');
        $second = $this->startRequest($user, 'race-second');
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        DB::commit();

        $results = [$this->finishRequest($first), $this->finishRequest($second)];
        usort($results, static fn (array $left, array $right): int => $left['status'] <=> $right['status']);

        $this->assertSame([201, 409], array_column($results, 'status'));
        $this->assertSame('card_quota_exceeded', $results[1]['body']['code']);
        $this->assertSame($limit, $user->cards()->count());
    }

    public static function quotaBoundaries(): array
    {
        return ['free' => [false, 2], 'pro' => [true, 10]];
    }

    public function test_locking_one_owner_does_not_block_another_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->lockOwner($owner);
        $blocked = $this->startRequest($owner, 'locked-owner-card');
        $this->waitForOwnerLock($blocked);
        $independent = $this->startRequest($other, 'independent-owner-card');
        $this->assertSame(201, $this->finishRequest($independent)['status']);
        $this->assertTrue($blocked[0]->isRunning());

        DB::commit();
        $this->assertSame(201, $this->finishRequest($blocked)['status']);
    }

    public function test_creation_reads_current_entitlement_after_the_lock_is_acquired(): void
    {
        $owner = User::factory()->create();
        $coverage = $this->grantCoverage($owner);
        Card::factory()->for($owner)->count(2)->create();

        $this->lockOwner($owner);
        $request = $this->startRequest($owner, 'revoked-while-waiting');
        $this->waitForOwnerLock($request);
        $coverage->revoked_at = CarbonImmutable::now('UTC');
        $coverage->save();
        DB::commit();

        $result = $this->finishRequest($request);
        $this->assertSame(409, $result['status']);
        $this->assertSame('card_quota_exceeded', $result['body']['code']);
        $this->assertSame(2, $owner->cards()->count());
    }

    public function test_conflicting_slug_rolls_back_and_releases_capacity(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Card::factory()->for($owner)->create();

        $this->lockOwner($owner);
        $request = $this->startRequest($owner, 'new-slug-conflict');
        // Validation has already accepted the slug when the request reaches the owner lock.
        $this->waitForOwnerLock($request);
        Card::factory()->for($other)->create(['slug' => 'new-slug-conflict']);
        DB::commit();

        $result = $this->finishRequest($request);
        $this->assertSame(422, $result['status']);
        $this->assertSame(['The slug has already been taken.'], $result['body']['errors']['slug']);
        $this->assertSame(1, $owner->cards()->count());
        $this->assertSame(201, $this->finishRequest($this->startRequest($owner, 'available-after-rollback'))['status']);
        $this->assertSame(2, $owner->cards()->count());
    }

    public function test_reconcilers_and_creation_share_the_owner_lock(): void
    {
        $owner = User::factory()->create();
        Card::factory()->for($owner)->count(4)->published()->create();

        $this->lockOwner($owner);
        $first = $this->startRequest($owner, '', 'reconcile');
        $second = $this->startRequest($owner, '', 'reconcile');
        $creation = $this->startRequest($owner, 'concurrent-over-limit');
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        $this->waitForOwnerLock($creation);
        DB::commit();

        $results = [$this->finishRequest($first)['body']['archived'], $this->finishRequest($second)['body']['archived']];
        sort($results);
        $this->assertSame([0, 2], $results);
        $this->assertSame(409, $this->finishRequest($creation)['status']);
        $this->assertSame(4, $owner->cards()->count());
        $this->assertSame(2, $owner->cards()->whereNull('archived_at')->count());
    }

    #[DataProvider('restorationRaces')]
    public function test_concurrent_restorations(bool $pro, int $limit, bool $duplicate, bool $enforced): void
    {
        $owner = User::factory()->create();
        if ($pro) {
            $this->grantCoverage($owner);
        }
        Card::factory()->for($owner)->count($limit - 1)->create();
        $archives = Card::factory()->for($owner)->count(2)->create(['archived_at' => now()]);
        $operation = $enforced ? 'restore-api' : 'restore-api-unlimited';

        $this->lockOwner($owner);
        $first = $this->startRequest($owner, $archives[0]->id, $operation);
        $second = $this->startRequest($owner, $archives[$duplicate ? 0 : 1]->id, $operation);
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        DB::commit();

        $results = [$this->finishRequest($first), $this->finishRequest($second)];
        usort($results, static fn (array $left, array $right): int => $left['status'] <=> $right['status']);
        $conflict = $enforced && ! $duplicate;
        $this->assertSame([200, $conflict ? 409 : 200], array_column($results, 'status'));
        if ($conflict) {
            $this->assertSame('restore_capacity_exceeded', $results[1]['body']['code']);
        }
        $this->assertSame($enforced ? $limit : $limit + 1, $owner->cards()->whereNull('archived_at')->count());
        $this->assertSame($limit + 1, $owner->cards()->count());
    }

    public static function restorationRaces(): array
    {
        return [
            'free' => [false, 2, false, true],
            'pro' => [true, 10, false, true],
            'duplicate' => [false, 2, true, true],
            'unenforced' => [false, 2, false, false],
        ];
    }

    #[DataProvider('archiveRaceOperations')]
    public function test_restore_serializes_with_card_mutations(string $operation, int $status): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->published()->create();
        $archived = Card::factory()->for($owner)->published()->create(['archived_at' => now()]);
        $unrelated = Card::factory()->create(['archived_at' => now()]);
        $target = $operation === 'create' ? 'overlap-create' : $active->id;
        if ($operation === 'reconcile') {
            Card::factory()->for($owner)->count(2)->create();
        }

        $this->lockOwner($owner);
        $restore = $this->startRequest($owner, $archived->id, 'restore-api');
        $mutation = $this->startRequest($owner, $target, $operation);
        $this->waitForOwnerLock($restore);
        $this->waitForOwnerLock($mutation);
        $independent = $this->startRequest($unrelated->user, $unrelated->id, 'restore-api');
        $this->assertSame(200, $this->finishRequest($independent)['status']);
        DB::commit();

        $restoreResult = $this->finishRequest($restore);
        $this->assertSame($operation === 'reconcile' ? 409 : 200, $restoreResult['status']);
        $this->assertSame($status, $this->finishRequest($mutation)['status']);
        $this->assertTrue($archived->refresh()->is_published);
        $this->assertSame($operation === 'reconcile', $archived->archived_at !== null);
        $this->assertLessThanOrEqual(2, $owner->cards()->whereNull('archived_at')->count());
    }

    public static function archiveRaceOperations(): array
    {
        return [
            'archive' => ['archive-api', 200],
            'create' => ['create', 409],
            'delete' => ['delete-card', 204],
            'publish' => ['publish', 200],
            'reconcile' => ['reconcile', 200],
        ];
    }

    public function test_concurrent_swaps_cannot_displace_the_same_active_card_twice(): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->published()->create();
        $archives = Card::factory()->for($owner)->count(2)->create();
        foreach ($archives as $archive) {
            app(CardAvailability::class)->archive($owner, $archive->id);
        }

        $this->lockOwner($owner);
        $first = $this->startRequest($owner, $active->id, 'swap', $archives[0]->id);
        $second = $this->startRequest($owner, $active->id, 'swap', $archives[1]->id);
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        DB::commit();

        $statuses = [$this->finishRequest($first)['status'], $this->finishRequest($second)['status']];
        sort($statuses);
        $this->assertSame([200, 404], $statuses);
        $this->assertSame(1, $owner->cards()->whereNull('archived_at')->count());
        $this->assertNotNull($active->fresh()->archived_at);
        $this->assertTrue($active->fresh()->is_published);
    }

    #[DataProvider('swapPairs')]
    public function test_concurrent_customer_swaps_cannot_displace_or_restore_twice(int $outgoing, int $incoming): void
    {
        $owner = User::factory()->create();
        $active = Card::factory()->for($owner)->count(2)->create();
        $archived = Card::factory()->for($owner)->count(2)->create(['archived_at' => now()]);

        $this->lockOwner($owner);
        $first = $this->startRequest($owner, $active[0]->id, 'swap-api', $archived[0]->id);
        $second = $this->startRequest($owner, $active[$outgoing]->id, 'swap-api', $archived[$incoming]->id);
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        DB::commit();

        $results = [$this->finishRequest($first), $this->finishRequest($second)];
        $this->assertEqualsCanonicalizing([200, 409], array_column($results, 'status'));
        foreach ($results as $result) {
            if ($result['status'] === 409) {
                $this->assertSame('swap_state_conflict', $result['body']['code']);
            }
        }
        $this->assertSame(1, $owner->cards()->whereIn('id', $archived->modelKeys())->whereNull('archived_at')->count());
        $this->assertSame(2, $owner->cards()->whereNull('archived_at')->count());
        $this->assertSame(4, $owner->cards()->count());
    }

    public static function swapPairs(): array
    {
        return ['duplicate' => [0, 0], 'same outgoing' => [0, 1], 'same incoming' => [1, 0]];
    }

    #[DataProvider('swapCompetitors')]
    public function test_customer_swap_serializes_with_existing_writes(string $operation, int $otherStatus, array $swapStatuses): void
    {
        $owner = User::factory()->create();
        $outgoing = Card::factory()->for($owner)->create();
        $incoming = Card::factory()->for($owner)->create(['archived_at' => now()]);
        if ($operation === 'reconcile') {
            $outgoing->update(['is_published' => true]);
            Card::factory()->for($owner)->published()->create();
            $excess = Card::factory()->for($owner)->create();
        }
        $otherOwner = User::factory()->create();
        $otherOutgoing = Card::factory()->for($otherOwner)->create();
        $otherIncoming = Card::factory()->for($otherOwner)->create(['archived_at' => now()]);
        $target = match ($operation) {
            'create' => 'swap-overlap-create',
            'restore-api' => $incoming->id,
            default => $outgoing->id,
        };

        $this->lockOwner($owner);
        $swap = $this->startRequest($owner, $outgoing->id, 'swap-api', $incoming->id);
        $other = $this->startRequest($owner, $target, $operation);
        $this->waitForOwnerLock($swap);
        $this->waitForOwnerLock($other);
        $independent = $this->startRequest($otherOwner, $otherOutgoing->id, 'swap-api', $otherIncoming->id);
        $this->assertSame(200, $this->finishRequest($independent)['status']);
        DB::commit();

        $swapResult = $this->finishRequest($swap);
        $this->assertContains($swapResult['status'], $swapStatuses);
        $this->assertSame($otherStatus, $this->finishRequest($other)['status']);
        $this->assertSame(match ($operation) {
            'delete-card' => 1,
            'reconcile' => 4,
            default => 2,
        }, $owner->cards()->count());
        $this->assertLessThanOrEqual(2, $owner->cards()->whereNull('archived_at')->count());
        if ($swapResult['status'] === 200) {
            $this->assertNull($incoming->refresh()->archived_at);
        }
        if ($operation === 'publish') {
            $this->assertTrue($outgoing->refresh()->is_published);
            $this->assertNotNull($outgoing->archived_at);
        }
        if ($operation === 'reconcile') {
            $this->assertNotNull($excess->refresh()->archived_at);
        }
    }

    public static function swapCompetitors(): array
    {
        return [
            'archive' => ['archive-api', 200, [200, 409]],
            'restore' => ['restore-api', 200, [200, 409]],
            'deletion' => ['delete-card', 204, [200, 404]],
            'creation' => ['create', 409, [200]],
            'reconciliation' => ['reconcile', 200, [200]],
            'publication' => ['publish', 200, [200]],
        ];
    }

    public function test_overlapping_replacement_requests_cannot_overwrite_a_newer_selection(): void
    {
        $owner = User::factory()->create();
        $this->grantCoverage($owner);
        $cards = Card::factory()->for($owner)->count(2)->create();
        $this->lockOwner($owner);
        $first = $this->startRequest($owner, $cards[0]->id, 'retention-api');
        $second = $this->startRequest($owner, $cards[1]->id, 'retention-api');
        $this->waitForOwnerLock($first);
        $this->waitForOwnerLock($second);
        DB::commit();

        $results = [$this->finishRequest($first), $this->finishRequest($second)];
        usort($results, static fn (array $left, array $right): int => $left['status'] <=> $right['status']);
        $this->assertSame([200, 409], array_column($results, 'status'));
        $this->assertSame('retention_selection_conflict', $results[1]['body']['code']);
        $this->assertSame(
            $results[0]['body']['data']['selections'][0]['card_id'],
            DB::table('card_retention_selections')->where('user_id', $owner->id)->value('card_id'),
        );
    }

    #[DataProvider('retentionCompetitors')]
    public function test_retention_replacement_serializes_with_card_changes(string $operation): void
    {
        $owner = User::factory()->create();
        $this->grantCoverage($owner);
        $selected = Card::factory()->for($owner)->create();
        $incoming = Card::factory()->for($owner)->create(['archived_at' => now()]);
        $this->lockOwner($owner);
        $retention = $this->startRequest($owner, $selected->id, 'retention-api');
        $change = $this->startRequest($owner, $selected->id, $operation, $incoming->id);
        $this->waitForOwnerLock($retention);
        $this->waitForOwnerLock($change);
        DB::commit();

        $outcome = $this->finishRequest($retention);
        $this->assertContains($outcome['status'], [200, 422]);
        $this->assertSame($operation === 'delete-card' ? 204 : 200, $this->finishRequest($change)['status']);
        $this->assertSame(
            $outcome['status'] === 200 && $operation !== 'delete-card' ? $selected->id : null,
            DB::table('card_retention_selections')->where('user_id', $owner->id)->value('card_id'),
        );
    }

    public static function retentionCompetitors(): array
    {
        return [['delete-card'], ['archive-api'], ['swap-api']];
    }

    public function test_waiting_replacement_cannot_recreate_a_cascaded_selection(): void
    {
        $owner = User::factory()->create();
        $this->grantCoverage($owner);
        $selected = Card::factory()->for($owner)->create();
        $desired = Card::factory()->for($owner)->create();
        app(CardAvailability::class)->saveSelection($owner, [$selected->id]);

        $this->lockOwner($owner);
        $retention = $this->startRequest($owner, $desired->id, 'retention-api', $selected->id);
        $this->waitForOwnerLock($retention);
        $selected->delete();
        DB::commit();

        $result = $this->finishRequest($retention);
        $this->assertSame(409, $result['status']);
        $this->assertSame('retention_selection_conflict', $result['body']['code']);
        $this->assertDatabaseMissing('card_retention_selections', ['user_id' => $owner->id]);
    }

    #[DataProvider('expiryWindows')]
    public function test_retention_request_waiting_across_expiry_loses_write_permission(string $window): void
    {
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->create();
        $expiry = CarbonImmutable::now('UTC')->addSeconds(12);
        $coverage = match ($window) {
            'transition' => ['transition_starts_at' => $expiry->subDays(30), 'transition_expires_at' => $expiry],
            'grace' => [
                'coverage_starts_at' => $expiry->subDays(8),
                'paid_through_at' => $expiry->subDays(7),
                'failed_renewal_at' => $expiry->subDays(7),
                'grace_until_at' => $expiry,
            ],
            default => ['coverage_starts_at' => $expiry->subDay(), 'paid_through_at' => $expiry],
        };
        $owner->accountEntitlement()->save((new AccountEntitlement)->forceFill($coverage));
        $originalCard = $card->fresh()->getRawOriginal();
        if ($window === 'grace') {
            config(['entitlements.enforcement_enabled' => true]);
            $this->assertTrue(app(CardAvailability::class)->retentionSelections($owner, CarbonImmutable::now('UTC'))['can_update']);
        }

        $this->lockOwner($owner);
        $retention = $this->startRequest($owner, $card->id, 'retention-api');
        $this->waitForOwnerLock($retention);
        $this->assertTrue(CarbonImmutable::now('UTC') < $expiry);
        // The lock wait is confirmed in PostgreSQL; release it only once the known boundary passes.
        while (CarbonImmutable::now('UTC') < $expiry) {
            usleep(20_000);
        }
        $this->assertGreaterThanOrEqual($expiry, CarbonImmutable::now('UTC'));
        DB::commit();

        $result = $this->finishRequest($retention);
        $this->assertSame(403, $result['status']);
        $this->assertSame('retention_selection_unavailable', $result['body']['code']);
        $this->assertDatabaseMissing('card_retention_selections', ['user_id' => $owner->id]);
        $this->assertSame($originalCard, $card->fresh()->getRawOriginal());
    }

    public static function expiryWindows(): array
    {
        return [['paid'], ['transition'], 'failed-renewal grace' => ['grace']];
    }

    public function test_retention_replacement_serializes_with_reconciliation_without_blocking_another_owner(): void
    {
        $owner = User::factory()->create();
        $independentOwner = User::factory()->create();
        $this->grantCoverage($owner);
        $this->grantCoverage($independentOwner);
        $published = Card::factory()->for($owner)->published()->count(9)->create();
        $preferredDraft = Card::factory()->for($owner)->create(['is_published' => false]);
        $excessDraft = Card::factory()->for($owner)->create(['is_published' => false, 'created_at' => now()->subDay()]);
        $independentCard = Card::factory()->for($independentOwner)->create();
        $independentOriginal = $independentCard->fresh()->getRawOriginal();
        $replacementCard = $published->first();
        DB::table('card_retention_selections')->insert(['user_id' => $owner->id, 'card_id' => $preferredDraft->id, 'slot' => 1]);

        $this->lockOwner($owner);
        $retention = $this->startRequest($owner, $replacementCard->id, 'retention-api', $preferredDraft->id);
        $reconciliation = $this->startRequest($owner, $excessDraft->id, 'reconcile');
        $this->waitForOwnerLock($retention);
        $this->waitForOwnerLock($reconciliation);

        $independent = $this->finishRequest($this->startRequest($independentOwner, $independentCard->id, 'retention-api'));
        $this->assertSame(200, $independent['status']);
        $this->assertSame([['slot' => 1, 'card_id' => $independentCard->id, 'eligible' => true]], $independent['body']['data']['selections']);
        $this->assertSame([1 => $independentCard->id], DB::table('card_retention_selections')->where('user_id', $independentOwner->id)->pluck('card_id', 'slot')->all());
        DB::commit();

        $replaced = $this->finishRequest($retention);
        $reconciled = $this->finishRequest($reconciliation);
        $this->assertSame(200, $replaced['status']);
        $this->assertSame([['slot' => 1, 'card_id' => $replacementCard->id, 'eligible' => true]], $replaced['body']['data']['selections']);
        $this->assertSame(200, $reconciled['status']);
        // The first writer archives the excess draft using the old preference; the second has no excess left.
        $this->assertContains($reconciled['body']['archived'], [0, 1]);
        $this->assertSame([1 => $replacementCard->id], DB::table('card_retention_selections')->where('user_id', $owner->id)->pluck('card_id', 'slot')->all());
        $this->assertSame([1 => $independentCard->id], DB::table('card_retention_selections')->where('user_id', $independentOwner->id)->pluck('card_id', 'slot')->all());
        $this->assertEqualsCanonicalizing([...$published->modelKeys(), $preferredDraft->id], $owner->cards()->whereNull('archived_at')->pluck('id')->all());
        $this->assertSame([$excessDraft->id], $owner->cards()->whereNotNull('archived_at')->pluck('id')->all());
        $this->assertEqualsCanonicalizing($published->modelKeys(), $owner->cards()->where('is_published', true)->pluck('id')->all());
        $this->assertSame(1, $independentOwner->cards()->count());
        $this->assertSame($independentOriginal, $independentCard->fresh()->getRawOriginal());
    }

    public function test_waiting_swap_and_retention_see_trusted_coverage_change(): void
    {
        $owner = User::factory()->create();
        $coverage = $this->grantCoverage($owner);
        $coverage->forceFill([
            'transition_starts_at' => now()->subDay(),
            'transition_expires_at' => now()->addDays(29),
        ])->save();
        $active = Card::factory()->for($owner)->count(3)->create();
        $incoming = Card::factory()->for($owner)->create(['archived_at' => now()]);

        $this->lockOwner($owner);
        $swap = $this->startRequest($owner, $active[0]->id, 'swap-api', $incoming->id);
        $retention = $this->startRequest($owner, $active[0]->id, 'retention-api');
        $this->waitForOwnerLock($swap);
        $this->waitForOwnerLock($retention);
        $coverage->revoked_at = CarbonImmutable::now('UTC');
        $coverage->save();
        DB::commit();

        $swapResult = $this->finishRequest($swap);
        $this->assertSame(409, $swapResult['status']);
        $this->assertSame('swap_capacity_exceeded', $swapResult['body']['code']);
        $this->assertSame(200, $this->finishRequest($retention)['status']);
        $this->assertSame(3, $owner->cards()->whereNull('archived_at')->count());
        $this->assertNotNull($incoming->refresh()->archived_at);
        $this->assertDatabaseHas('card_retention_selections', ['user_id' => $owner->id, 'card_id' => $active[0]->id]);
    }

    public function test_waiting_publication_change_preserves_the_pre_mutation_retention_order(): void
    {
        $owner = User::factory()->create();
        $olderDraft = Card::factory()->for($owner)->create(['created_at' => now()->subDay()]);
        $published = Card::factory()->for($owner)->published()->count(2)->create();

        $this->lockOwner($owner);
        $publication = $this->startRequest($owner, $olderDraft->id, 'publish');
        $reconciliation = $this->startRequest($owner, '', 'reconcile');
        $this->waitForOwnerLock($publication);
        $this->waitForOwnerLock($reconciliation);
        DB::commit();

        $this->assertSame(200, $this->finishRequest($publication)['status']);
        $this->assertSame(200, $this->finishRequest($reconciliation)['status']);
        $this->assertTrue($olderDraft->fresh()->is_published);
        $this->assertNotNull($olderDraft->fresh()->archived_at);
        $this->assertEqualsCanonicalizing($published->pluck('id')->all(), $owner->cards()->whereNull('archived_at')->pluck('id')->all());
    }

    #[DataProvider('publicStateChanges')]
    public function test_public_read_sees_a_committed_snapshot_without_waiting_for_the_owner_lock(string $change, int $before, int $after): void
    {
        $owner = User::factory()->create();
        $target = Card::factory()->for($owner)->published()->create();
        $availability = app(CardAvailability::class);
        if ($change === 'restore') {
            $availability->archive($owner, $target->id);
        }
        if ($change === 'swap') {
            $replacement = Card::factory()->for($owner)->published()->create();
            $availability->archive($owner, $replacement->id);
        }
        if (in_array($change, ['reconcile', 'revoke'], true)) {
            Card::factory()->for($owner)->published()->count(2)->create(['created_at' => now()->subDay()]);
            if ($change === 'revoke') {
                $coverage = $this->grantCoverage($owner);
            }
        }

        $this->lockOwner($owner);
        match ($change) {
            'archive' => $availability->archive($owner, $target->id),
            'restore' => $availability->restore($owner, $target->id),
            'swap' => $availability->swap($owner, $target->id, $replacement->id),
            'unpublish' => $target->update(['is_published' => false]),
            'reconcile' => $availability->reconcile($owner),
            'revoke' => $coverage->forceFill(['revoked_at' => now()])->save(),
        };
        $this->assertSame($before, $this->finishRequest($this->startRequest($owner, $target->slug, 'public-read'))['status']);
        DB::commit();

        $this->assertSame($after, $this->finishRequest($this->startRequest($owner, $target->slug, 'public-read'))['status']);
    }

    public static function publicStateChanges(): array
    {
        return [
            ['archive', 200, 404], ['restore', 404, 200], ['swap', 200, 404],
            ['unpublish', 200, 404], ['reconcile', 404, 404], ['revoke', 200, 404],
        ];
    }

    public function test_event_waiting_for_archive_does_not_insert_after_archive_commits(): void
    {
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->published()->create();
        $this->lockOwner($owner);
        app(CardAvailability::class)->archive($owner, $card->id);
        $event = $this->startRequest($owner, $card->slug, 'public-event');
        $this->waitForOwnerLock($event);
        DB::commit();

        $this->assertSame(404, $this->finishRequest($event)['status']);
        $this->assertSame(0, $card->events()->count());
    }

    public function test_filtered_listing_keeps_one_snapshot_when_an_archive_commits_during_the_read(): void
    {
        $owner = User::factory()->create();
        $card = Card::factory()->for($owner)->published()->create();
        $changed = false;
        DB::listen(function (QueryExecuted $query) use ($owner, $card, &$changed): void {
            if ($changed || ! str_contains($query->sql, 'as "page_cards"')) {
                return;
            }
            $changed = true;
            $worker = $this->startRequest($owner, $card->id, 'archive-api');
            $this->assertSame(200, $this->finishRequest($worker)['status']);
        });

        $this->actingAs($owner)->getJson('/api/v1/cards?archive_state=active')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $card->id)
            ->assertJsonPath('data.0.effective_archived', false)->assertJsonPath('data.0.archived_at', null);
        $this->assertTrue($changed);
        $this->getJson('/api/v1/cards?archive_state=active')->assertOk()
            ->assertJsonPath('meta.total', 0)->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/cards?archive_state=archived')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.effective_archived', true);
    }

    private function grantCoverage(User $user): AccountEntitlement
    {
        $at = CarbonImmutable::now('UTC');
        $coverage = (new AccountEntitlement)->forceFill([
            'coverage_starts_at' => $at->subDay(),
            'paid_through_at' => $at->addDay(),
        ]);
        $user->accountEntitlement()->save($coverage);

        return $coverage;
    }

    private function lockOwner(User $user): void
    {
        DB::beginTransaction();
        User::query()->lockForUpdate()->findOrFail($user->id);
    }

    /** @return array{Process, string} */
    private function startRequest(User $user, string $target, string $operation = 'create', string $otherCardId = ''): array
    {
        $workerName = 'quota-'.Str::random(20);
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            $db = $app['db']->connection();
            if (! $app->environment('testing') || $db->getDriverName() !== 'pgsql'
                || $db->getDatabaseName() !== 'nought_one_test') {
                throw new RuntimeException('Quota workers require the isolated PostgreSQL test database.');
            }
            $db->selectOne("select set_config('application_name', ?, false)", [$argv[1]]);
            [, , $userId, $target, $operation, $otherCardId] = $argv;
            if (in_array($operation, ['reconcile', 'restore', 'swap'], true)) {
                $owner = App\Models\User::query()->findOrFail($userId);
                $availability = $app->make(App\Services\CardAvailability::class);
                try {
                    $archived = match ($operation) {
                        'reconcile' => $availability->reconcile($owner),
                        'restore' => $availability->restore($owner, $target),
                        'swap' => $availability->swap($owner, $target, $otherCardId),
                    };
                    echo json_encode(['status' => 200, 'body' => ['archived' => $archived]], JSON_THROW_ON_ERROR);
                } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
                    echo json_encode(['status' => 404], JSON_THROW_ON_ERROR);
                } catch (Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
                    echo json_encode(['status' => 409], JSON_THROW_ON_ERROR);
                }
                exit;
            }
            $public = in_array($operation, ['public-read', 'public-event'], true);
            [$path, $method, $payload] = match ($operation) {
                'public-read' => ['/api/v1/public/cards/'.$target, 'GET', null],
                'public-event' => ['/api/v1/public/cards/'.$target.'/events', 'POST', ['event_type' => 'view']],
                'restore-api', 'restore-api-unlimited' => ['/api/v1/cards/'.$target.'/archive', 'DELETE', null],
                'archive-api' => ['/api/v1/cards/'.$target.'/archive', 'PUT', null],
                'swap-api' => ['/api/v1/cards/swap', 'POST', ['archive_card_id' => $target, 'restore_card_id' => $otherCardId]],
                'retention-api' => ['/api/v1/me/retention-selections', 'PUT', [
                    'expected_selections' => $otherCardId === '' ? [] : [['slot' => 1, 'card_id' => $otherCardId]],
                    'selections' => [['slot' => 1, 'card_id' => $target]],
                ]],
                'delete-card' => ['/api/v1/cards/'.$target, 'DELETE', null],
                'create' => ['/api/v1/cards', 'POST', ['slug' => $target, 'display_name' => 'Concurrent card']],
                default => ['/api/v1/cards/'.$target, 'PATCH', ['is_published' => true]],
            };
            $app['config']->set('cors.allowed_origins', ['http://localhost:3000']);
            $request = Illuminate\Http\Request::create($path, $method, [], [], [], [
                'HTTP_ACCEPT' => 'application/json',
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => $public ? 'http://localhost:3000' : '',
            ], $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
            $app->instance('request', $request);
            if (! $public) {
                $app['auth']->guard('web')->setUser(App\Models\User::query()->findOrFail($userId));
            }
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
            PHP, '--', $workerName, $user->id, $target, $operation, $otherCardId], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => '',
            'DB_DATABASE' => 'nought_one_test',
            'ENTITLEMENT_ENFORCEMENT_ENABLED' => $operation === 'restore-api-unlimited' ? 'false' : 'true',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ], timeout: 45);
        $this->workers[] = $worker;
        $worker->start();

        return [$worker, $workerName];
    }

    /** @param array{Process, string} $request */
    private function waitForOwnerLock(array $request): void
    {
        [$worker, $workerName] = $request;
        $deadline = hrtime(true) + 15_000_000_000;
        do {
            DB::selectOne('select pg_stat_clear_snapshot()');
            $waiting = DB::selectOne(
                "select 1 from pg_stat_activity where application_name = ? and wait_event_type = 'Lock' and (query ilike '%for update%' or query ilike '%for share%')",
                [$workerName],
            );
            if ($waiting !== null) {
                $this->assertTrue($worker->isRunning());

                return;
            }
            usleep(20_000);
        } while ($worker->isRunning() && hrtime(true) < $deadline);

        $this->fail('Request did not wait on the owner row lock: '.$worker->getErrorOutput().' '.$worker->getOutput());
    }

    /** @param array{Process, string} $request */
    private function finishRequest(array $request): array
    {
        [$worker] = $request;

        $worker->wait();
        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());

        return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
