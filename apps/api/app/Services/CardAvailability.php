<?php

namespace App\Services;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CardAvailability
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public function isPubliclyAvailable(Card $card, CarbonImmutable $at): bool
    {
        return $this->findPublicCard($card->slug, $at, $card->id, $card->user_id) !== null;
    }

    public function findPublicCard(string $slug, CarbonImmutable $at, ?string $id = null, ?string $ownerId = null): ?Card
    {
        $query = Card::query()->where('cards.slug', $slug)
            ->where('cards.is_published', true)->whereNull('cards.archived_at')
            ->when($id !== null, fn ($query) => $query->whereKey($id))
            ->when($ownerId !== null, fn ($query) => $query->where('cards.user_id', $ownerId))
            ->select('cards.*');

        if (! $this->entitlements->enforcementEnabled()) {
            return $query->first();
        }

        // One PostgreSQL statement observes identity, entitlement and ordering at the same MVCC snapshot.
        $candidates = $this->snapshotCandidates($query->getConnection(), 'cards.user_id');
        $card = $query->leftJoin('account_entitlements as coverage', 'coverage.user_id', '=', 'cards.user_id')
            ->selectRaw('row_to_json(coverage) as coverage_snapshot')
            ->selectRaw('array_to_json(ARRAY('.$candidates->toSql().')) as retention_snapshot', $candidates->getBindings())
            ->first();
        if ($card === null) {
            return null;
        }

        $retained = $this->snapshotRetained($card->retention_snapshot, $this->snapshotCoverage($card->coverage_snapshot), $at);
        unset($card->coverage_snapshot, $card->retention_snapshot);

        return $retained === null || in_array($card->id, $retained, true) ? $card : null;
    }

    /** @return array{coverage: ?AccountEntitlement, total: int, non_archived: int, retained_ids: list<string>|null} */
    public function ownerSnapshot(User $owner, CarbonImmutable $at): array
    {
        $connection = $owner->getConnection();
        $counts = $connection->table('cards')->whereColumn('cards.user_id', 'users.id')
            ->selectRaw('count(*) as total, count(*) FILTER (WHERE archived_at IS NULL) as non_archived');
        $query = $owner->newQuery()->whereKey($owner->id)->toBase()
            ->leftJoin('account_entitlements as coverage', 'coverage.user_id', '=', 'users.id')
            ->joinLateral($counts, 'counts')
            ->select('counts.total', 'counts.non_archived')
            ->selectRaw('row_to_json(coverage) as coverage_snapshot');

        if ($this->entitlements->enforcementEnabled()) {
            $candidates = $this->snapshotCandidates($connection, 'users.id');
            $query->selectRaw('array_to_json(ARRAY('.$candidates->toSql().')) as retention_snapshot', $candidates->getBindings());
        }

        /** @var stdClass $row */
        $row = $query->firstOrFail();
        $coverage = $this->snapshotCoverage($row->coverage_snapshot);
        $retained = $this->snapshotRetained($row->retention_snapshot ?? null, $coverage, $at);

        return [
            'coverage' => $coverage,
            'total' => (int) $row->total,
            'non_archived' => $retained === null ? (int) $row->non_archived : count($retained),
            'retained_ids' => $retained,
        ];
    }

    /** @param iterable<Card> $cards */
    public function annotateOwnerCards(User $owner, iterable $cards, CarbonImmutable $at): void
    {
        $retained = $this->entitlements->enforcementEnabled() ? $this->ownerSnapshot($owner, $at)['retained_ids'] : null;
        foreach ($cards as $card) {
            $card->effective_archived = $card->archived_at !== null
                || ($retained !== null && ! in_array($card->id, $retained, true));
        }
    }

    public function reconcile(User $owner): int
    {
        return $this->mutate($owner, static fn (User $owner, ?AccountEntitlement $coverage, CarbonImmutable $at, int $archived): int => $archived);
    }

    /**
     * Resolve and reconcile before any write that could change the retention outcome.
     *
     * @template T
     *
     * @param  Closure(User, ?AccountEntitlement, CarbonImmutable, int): T  $operation
     * @return T
     */
    public function mutate(User $owner, Closure $operation): mixed
    {
        return $owner->getConnection()->transaction(function () use ($owner, $operation): mixed {
            $locked = $owner->newQuery()->lockForUpdate()->findOrFail($owner->getKey());
            $coverage = $locked->accountEntitlement()->first();
            $at = CarbonImmutable::now('UTC');
            $retained = $this->retainedIds($locked, $coverage, $at);
            $archived = $retained === null ? 0 : $this->activeCards($locked)
                ->whereNotIn('id', $retained)->toBase()->update(['archived_at' => $at->toIso8601String()]);

            return $operation($locked, $coverage, $at, $archived);
        });
    }

    /** @param list<string> $cardIds */
    public function saveSelection(User $owner, array $cardIds): void
    {
        if (count($cardIds) > 2 || count(array_unique($cardIds)) !== count($cardIds)
            || count(array_filter($cardIds, Str::isUuid(...))) !== count($cardIds)) {
            throw ValidationException::withMessages(['cards' => 'Select up to two different cards.']);
        }

        $this->mutate($owner, function (User $locked) use ($cardIds): void {
            if ($this->activeCards($locked)->whereIn('id', $cardIds)->count() !== count($cardIds)) {
                throw ValidationException::withMessages(['cards' => 'Select non-archived cards belonging to this account.']);
            }

            $connection = $locked->getConnection();
            $connection->table('card_retention_selections')->where('user_id', $locked->id)->delete();

            foreach (array_values($cardIds) as $index => $cardId) {
                $connection->table('card_retention_selections')->insert([
                    'user_id' => $locked->id, 'card_id' => $cardId, 'slot' => $index + 1,
                ]);
            }
        });
    }

    public function archive(User $owner, string $cardId): Card
    {
        return $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($cardId): Card {
            $card = $locked->cards()->findOrFail($cardId);
            if ($card->archived_at === null) {
                $this->writeArchiveState($card, $at);
            }

            return $this->archiveResponseCard($card);
        });
    }

    public function restore(User $owner, string $cardId): Card
    {
        return $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($cardId): Card {
            $card = $locked->cards()->findOrFail($cardId);
            if ($card->archived_at !== null) {
                if ($this->entitlements->enforcementEnabled()
                    && $this->activeCards($locked)->count() >= $this->nonArchivedLimit($coverage, $at)) {
                    throw new ConflictHttpException('Your non-archived card allowance has been reached.');
                }

                $this->writeArchiveState($card, null);
            }

            return $this->archiveResponseCard($card);
        });
    }

    private function archiveResponseCard(Card $card): Card
    {
        $card->refresh();
        // Reconciliation has already materialized the effective state under the owner lock.
        $card->effective_archived = $card->archived_at !== null;

        return $card->load(['links', 'assets']);
    }

    public function swap(User $owner, string $activeId, string $archivedId): void
    {
        $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($activeId, $archivedId): void {
            $active = $this->activeCards($locked)->findOrFail($activeId);
            $archived = $locked->cards()->whereNotNull('archived_at')->findOrFail($archivedId);

            $this->writeArchiveState($active, $at);
            $this->writeArchiveState($archived, null);
        });
    }

    /** @return list<string>|null Null means no commercial restriction on non-archived cards. */
    private function retainedIds(User $owner, ?AccountEntitlement $coverage, CarbonImmutable $at): ?array
    {
        $limit = $this->commercialLimit($coverage, $at);

        return $limit === null ? null : $this->rankedCandidates($owner->getConnection())
            ->where('candidate.user_id', $owner->id)->limit($limit)->pluck('candidate.id')->all();
    }

    private function rankedCandidates(Connection $connection): Builder
    {
        return $connection->table('cards as candidate')->select('candidate.id')->whereNull('candidate.archived_at')
            ->leftJoin('card_retention_selections as selection', function (JoinClause $join): void {
                $join->on('selection.user_id', '=', 'candidate.user_id')->on('selection.card_id', '=', 'candidate.id');
            })
            ->orderByRaw('selection.slot ASC NULLS LAST')
            ->orderByDesc('candidate.is_published')
            ->orderBy('candidate.created_at')
            ->orderBy('candidate.id');
    }

    private function snapshotCandidates(Connection $connection, string $ownerColumn): Builder
    {
        return $this->rankedCandidates($connection)->whereColumn('candidate.user_id', $ownerColumn)
            ->limit(max(array_column(config('entitlements.plans'), 'non_archived_limit')));
    }

    private function snapshotCoverage(?string $json): ?AccountEntitlement
    {
        $snapshot = json_decode($json ?? 'null', true, flags: JSON_THROW_ON_ERROR);

        return $snapshot === null ? null : (new AccountEntitlement)->newFromBuilder($snapshot);
    }

    /** @return list<string>|null */
    private function snapshotRetained(?string $json, ?AccountEntitlement $coverage, CarbonImmutable $at): ?array
    {
        $limit = $this->commercialLimit($coverage, $at);

        return $limit === null ? null : array_slice(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 0, $limit);
    }

    private function commercialLimit(?AccountEntitlement $coverage, CarbonImmutable $at): ?int
    {
        return ! $this->entitlements->enforcementEnabled() || $this->entitlements->inTransition($coverage, $at)
            ? null : $this->nonArchivedLimit($coverage, $at);
    }

    private function nonArchivedLimit(?AccountEntitlement $coverage, CarbonImmutable $at): int
    {
        $plan = $this->entitlements->effectivePlan($coverage, $at);

        return $this->entitlements->limitsAndCatalogue($plan)['non_archived_limit'];
    }

    /** @return HasMany<Card, User> */
    private function activeCards(User $owner): HasMany
    {
        return $owner->cards()->whereNull('cards.archived_at');
    }

    private function writeArchiveState(Card $card, ?CarbonImmutable $archivedAt): void
    {
        $card->newQuery()->whereKey($card->getKey())->toBase()->update([
            'archived_at' => $archivedAt?->toIso8601String(),
        ]);
    }
}
