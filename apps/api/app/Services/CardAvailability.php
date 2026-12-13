<?php

namespace App\Services;

use App\Models\AccountEntitlement;
use App\Models\Card;
use App\Models\User;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class CardAvailability
{
    public const MAX_RETENTION_SELECTIONS = 2;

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

        $coverage = $this->snapshotCoverage($card->coverage_snapshot);
        $retained = $this->snapshotRetained($card->retention_snapshot, $coverage, $at);
        $card->can_remove_promotional_branding = $this->entitlements->canRemovePromotionalBranding($coverage, $at);
        $card->can_use_premium_appearance = $this->entitlements->hasEnforcedProAccess($coverage, $at);
        unset($card->coverage_snapshot, $card->retention_snapshot);

        return $retained === null || in_array($card->id, $retained, true) ? $card : null;
    }

    /** @return array{coverage: ?AccountEntitlement, total: int, non_archived: int, retained_ids: list<string>|null, selections?: list<array{slot: int, card_id: string, non_archived: bool}>} */
    public function ownerSnapshot(User $owner, CarbonImmutable $at, bool $includeSelections = false): array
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

        if ($includeSelections) {
            $selections = $connection->table('card_retention_selections as saved')
                ->join('cards as selected', function (JoinClause $join): void {
                    $join->on('selected.id', '=', 'saved.card_id')->on('selected.user_id', '=', 'saved.user_id');
                })
                ->whereColumn('saved.user_id', 'users.id')
                ->select('saved.slot', 'saved.card_id')
                ->selectRaw('selected.archived_at IS NULL as non_archived')
                ->orderBy('saved.slot');
            $query->selectRaw('(SELECT coalesce(json_agg(choice ORDER BY choice.slot), \'[]\'::json) FROM ('.$selections->toSql().') as choice) as saved_selections', $selections->getBindings());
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
            ...($includeSelections ? ['selections' => json_decode($row->saved_selections, true, flags: JSON_THROW_ON_ERROR)] : []),
        ];
    }

    /** @param iterable<Card> $cards */
    public function annotateOwnerCards(User $owner, iterable $cards, CarbonImmutable $at): void
    {
        $snapshot = $this->entitlements->enforcementEnabled() ? $this->ownerSnapshot($owner, $at) : null;
        $retained = $snapshot['retained_ids'] ?? null;
        $canRemoveBranding = $this->entitlements->canRemovePromotionalBranding($snapshot['coverage'] ?? null, $at);
        $canUsePremiumAppearance = $this->entitlements->hasEnforcedProAccess($snapshot['coverage'] ?? null, $at);
        foreach ($cards as $card) {
            $card->can_remove_promotional_branding = $canRemoveBranding;
            $card->can_use_premium_appearance = $canUsePremiumAppearance;
            $card->effective_archived = $card->archived_at !== null
                || ($retained !== null && ! in_array($card->id, $retained, true));
        }
    }

    /** @return LengthAwarePaginator<int, Card> */
    public function ownerCardPage(User $owner, string $state, int $page, CarbonImmutable $at): LengthAwarePaginator
    {
        $connection = $owner->getConnection();
        $enforced = $this->entitlements->enforcementEnabled();
        $allowances = $enforced ? array_unique(array_column(config('entitlements.plans'), 'non_archived_limit')) : [];
        $policies = $connection->query()->selectRaw('null::integer as allowance');
        foreach ($allowances as $allowance) {
            $policies->unionAll($connection->query()->selectRaw('?::integer', [$allowance]));
        }

        // Read coverage and one bounded page per possible allowance in one MVCC
        // snapshot. The existing PHP resolver selects the authoritative result.
        $candidates = $this->snapshotCandidates($connection, 'users.id');
        $retention = $enforced
            ? $connection->query()->selectRaw('ARRAY('.$candidates->toSql().') as ids', $candidates->getBindings())
            : $connection->query()->selectRaw('ARRAY[]::uuid[] as ids');
        $classified = $connection->table('cards')->whereColumn('cards.user_id', 'users.id')
            ->select('cards.*')
            ->selectRaw('(cards.archived_at is not null or (policy.allowance is not null
                and not (cards.id = any(retention.ids[1:policy.allowance])))) as effective_archived');
        $matches = $connection->query()->fromSub($classified, 'classified');
        if ($state !== 'all') {
            $matches->where('effective_archived', $state === 'archived');
        }
        $rows = (clone $matches)->orderByDesc('created_at')->orderByDesc('id')->forPage($page, 15);
        $result = $connection->query()
            ->selectSub((clone $matches)->selectRaw('count(*)'), 'total')
            ->selectSub($connection->query()->fromSub($rows, 'page_cards')
                ->selectRaw('json_agg(page_cards order by created_at desc, id desc)'), 'cards');
        $snapshots = $owner->newQuery()->whereKey($owner->id)->toBase()
            ->leftJoin('account_entitlements as coverage', 'coverage.user_id', '=', 'users.id')
            ->joinLateral($retention, 'retention')
            ->crossJoinSub($policies, 'policy')
            ->joinLateral($result, 'result')
            ->select('policy.allowance', 'result.total', 'result.cards')
            ->selectRaw('row_to_json(coverage) as coverage_snapshot')
            ->get();

        if ($snapshots->isEmpty()) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
        $coverage = $this->snapshotCoverage($snapshots->first()->coverage_snapshot);
        $allowance = $this->commercialLimit($coverage, $at);
        $snapshot = $snapshots->firstWhere('allowance', '===', $allowance);
        $attributes = json_decode($snapshot->cards ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $canRemoveBranding = $this->entitlements->canRemovePromotionalBranding($coverage, $at);
        $canUsePremiumAppearance = $this->entitlements->hasEnforcedProAccess($coverage, $at);
        foreach ($attributes as &$card) {
            $card['can_remove_promotional_branding'] = $canRemoveBranding;
            $card['can_use_premium_appearance'] = $canUsePremiumAppearance;
            // JSON aggregation decodes the JSONB value; Eloquent's cast expects raw JSON.
            $card['theme_settings'] = $card['theme_settings'] === null ? null : json_encode($card['theme_settings'], JSON_THROW_ON_ERROR);
        }
        unset($card);
        $cards = $owner->cards()->getRelated()->hydrate($attributes);

        return new LengthAwarePaginator($cards, (int) $snapshot->total, 15, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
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
        if (count($cardIds) > self::MAX_RETENTION_SELECTIONS || count(array_unique($cardIds)) !== count($cardIds)
            || count(array_filter($cardIds, Str::isUuid(...))) !== count($cardIds)) {
            throw ValidationException::withMessages(['cards' => 'Select up to two different cards.']);
        }

        $this->mutate($owner, function (User $locked) use ($cardIds): void {
            if ($this->activeCards($locked)->whereIn('id', $cardIds)->count() !== count($cardIds)) {
                throw ValidationException::withMessages(['cards' => 'Select non-archived cards belonging to this account.']);
            }

            $selections = [];
            foreach (array_values($cardIds) as $index => $cardId) {
                $selections[$index + 1] = $cardId;
            }
            $this->writeSelections($locked, $selections);
        });
    }

    public function retentionSelections(User $owner, CarbonImmutable $at): array
    {
        $snapshot = $this->ownerSnapshot($owner, $at, includeSelections: true);
        $retained = $snapshot['retained_ids'];

        return [
            'can_update' => $this->canUpdateSelections($snapshot['coverage'], $at),
            'max_selections' => self::MAX_RETENTION_SELECTIONS,
            'selections' => array_map(static fn (array $selection): array => [
                'slot' => $selection['slot'],
                'card_id' => $selection['card_id'],
                'eligible' => $selection['non_archived']
                    && ($retained === null || in_array($selection['card_id'], $retained, true)),
            ], $snapshot['selections']),
        ];
    }

    /**
     * @param  array<int, string>  $expected
     * @param  array<int, string>  $desired
     */
    public function replaceRetentionSelections(User $owner, array $expected, array $desired): array
    {
        return $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($expected, $desired): array {
            if (! $this->canUpdateSelections($coverage, $at)) {
                throw $this->mutationError(403, 'retention_selection_unavailable', 'Retention selections cannot be updated right now.');
            }

            $current = $locked->getConnection()->table('card_retention_selections')
                ->where('user_id', $locked->id)->orderBy('slot')->pluck('card_id', 'slot')->all();
            if ($expected !== $current) {
                throw $this->mutationError(409, 'retention_selection_conflict', 'Your retention selections have changed.');
            }

            // An unchanged pair can remain saved even if its card is archived.
            $changed = array_diff_assoc($desired, $current);
            if ($changed !== [] && $this->activeCards($locked)->whereIn('id', array_values($changed))->count() !== count($changed)) {
                throw ValidationException::withMessages(['selections' => 'Select eligible cards belonging to this account.']);
            }

            if ($desired !== $current) {
                $this->writeSelections($locked, $desired);
            }

            return $this->retentionSelections($locked, $at);
        });
    }

    private function canUpdateSelections(?AccountEntitlement $coverage, CarbonImmutable $at): bool
    {
        return $this->entitlements->enforcementEnabled()
            && ($this->entitlements->effectivePlan($coverage, $at) === PlanId::Pro
                || $this->entitlements->inTransition($coverage, $at));
    }

    /** @param array<int, string> $selections */
    private function writeSelections(User $owner, array $selections): void
    {
        $table = $owner->getConnection()->table('card_retention_selections');
        (clone $table)->where('user_id', $owner->id)->delete();

        foreach ($selections as $slot => $cardId) {
            $table->insert(['user_id' => $owner->id, 'card_id' => $cardId, 'slot' => $slot]);
        }
    }

    public function archive(User $owner, string $cardId): Card
    {
        return $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($cardId): Card {
            $card = $locked->cards()->findOrFail($cardId);
            if ($card->archived_at === null) {
                $this->writeArchiveState($card, $at);
            }

            return $this->archiveResponseCard($card, $coverage, $at);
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

            return $this->archiveResponseCard($card, $coverage, $at);
        });
    }

    private function archiveResponseCard(Card $card, ?AccountEntitlement $coverage, CarbonImmutable $at): Card
    {
        $card->refresh();
        $card->can_remove_promotional_branding = $this->entitlements->canRemovePromotionalBranding($coverage, $at);
        $card->can_use_premium_appearance = $this->entitlements->hasEnforcedProAccess($coverage, $at);
        // Reconciliation has already materialized the effective state under the owner lock.
        $card->effective_archived = $card->archived_at !== null;

        return $card->load(['links', 'assets']);
    }

    public function swap(User $owner, string $activeId, string $archivedId): void
    {
        $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($activeId, $archivedId): void {
            $active = $this->activeCards($locked)->findOrFail($activeId);
            $archived = $locked->cards()->whereNotNull('archived_at')->findOrFail($archivedId);

            $this->exchangeArchiveStates($active, $archived, $at);
        });
    }

    /** @return array{archived_card: Card, restored_card: Card} */
    public function swapForOwner(User $owner, string $activeId, string $archivedId): array
    {
        return $this->mutate($owner, function (User $locked, ?AccountEntitlement $coverage, CarbonImmutable $at) use ($activeId, $archivedId): array {
            $cards = $locked->cards()->whereIn('id', [$activeId, $archivedId])->get()->keyBy('id');
            $active = $cards->get($activeId);
            $archived = $cards->get($archivedId);
            if ($active === null || $archived === null) {
                throw new ModelNotFoundException;
            }

            if ($active->archived_at !== null || $archived->archived_at === null) {
                throw $this->mutationError(409, 'swap_state_conflict', 'The cards are no longer in the expected archive states.');
            }

            if ($this->entitlements->enforcementEnabled() && $this->activeCards($locked)->count() > $this->nonArchivedLimit($coverage, $at)) {
                throw $this->mutationError(409, 'swap_capacity_exceeded', 'Your non-archived card count exceeds your allowance.');
            }

            $this->exchangeArchiveStates($active, $archived, $at);

            return [
                'archived_card' => $this->archiveResponseCard($active, $coverage, $at),
                'restored_card' => $this->archiveResponseCard($archived, $coverage, $at),
            ];
        });
    }

    private function exchangeArchiveStates(Card $active, Card $archived, CarbonImmutable $at): void
    {
        $this->writeArchiveState($active, $at);
        $this->writeArchiveState($archived, null);
    }

    private function mutationError(int $status, string $code, string $message): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => $message, 'code' => $code], $status)
            ->header('Cache-Control', 'private, no-store'));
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

    /** Build the read-only retention ranking for a qualified owner column in the enclosing query. */
    public function snapshotCandidates(Connection $connection, string $ownerColumn): Builder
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
