<?php

namespace App\Console\Commands;

use App\Models\AccountEntitlement;
use App\Services\CardAvailability;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AccountTransitionInventory extends Command
{
    protected $signature = 'accounts:transition-inventory {--json : Output aggregate counts as JSON}';

    protected $description = 'Report read-only account transition readiness and advisory quota exposure';

    public function handle(Entitlements $entitlements, CardAvailability $availability): int
    {
        $at = CarbonImmutable::now('UTC');
        $enforcement = $entitlements->enforcementEnabled();
        $connection = DB::connection();
        $cards = $connection->table('cards')->whereColumn('cards.user_id', 'users.id')
            ->selectRaw('count(*) as cards_total,
                count(*) FILTER (WHERE archived_at IS NOT NULL) as cards_archived,
                count(*) FILTER (WHERE archived_at IS NULL) as cards_non_archived,
                count(*) FILTER (WHERE is_published) as cards_published,
                count(*) FILTER (WHERE is_published AND archived_at IS NOT NULL) as cards_published_archived');
        $selections = $connection->table('card_retention_selections as saved')
            ->whereColumn('saved.user_id', 'users.id')
            ->leftJoin('cards as selected', 'saved.card_id', '=', 'selected.id')
            ->selectRaw('count(*) as saved_slots, count(DISTINCT saved.card_id) as unique_selected_cards,
                count(*) FILTER (WHERE selected.id IS NULL) as missing_selected_cards,
                count(*) FILTER (WHERE selected.user_id <> saved.user_id) as foreign_selected_cards,
                count(*) FILTER (WHERE selected.archived_at IS NOT NULL) as archived_selected_cards');

        $accounts = $connection->table('users')
            ->leftJoin('account_entitlements as coverage', 'coverage.user_id', '=', 'users.id')
            ->joinLateral($cards, 'card_counts')
            ->joinLateral($selections, 'selection_counts')
            ->select('users.id', 'card_counts.*', 'selection_counts.*')
            ->selectRaw('row_to_json(coverage) as coverage_snapshot');

        if ($enforcement) {
            $ranked = $availability->snapshotCandidates($connection, 'users.id')
                ->select('candidate.is_published');
            $accounts->selectRaw('array_to_json(ARRAY('.$ranked->toSql().')) as ranked_publication', $ranked->getBindings());
        }

        $counts = array_fill_keys([
            'accounts_total', 'plan_free', 'plan_pro',
            'coverage_missing', 'coverage_none', 'coverage_paid', 'coverage_grace',
            'coverage_future', 'coverage_expired', 'coverage_suspended', 'coverage_revoked', 'coverage_invalid',
            'cards_total', 'cards_archived', 'cards_non_archived', 'cards_published', 'cards_published_archived',
            'cards_effectively_public', 'accounts_above_creation_limit', 'accounts_above_non_archived_limit',
            'total_card_excess', 'non_archived_card_excess', 'accounts_creation_restricted',
            'accounts_with_effective_archive_overflow',
            'transition_none', 'transition_scheduled', 'transition_active', 'transition_expired',
            'retention_none', 'retention_partial', 'retention_complete', 'retention_review',
            'accounts_with_preferences', 'saved_slots', 'unique_selected_cards',
            'missing_selected_cards', 'foreign_selected_cards', 'archived_selected_cards',
            'accounts_to_review',
        ], 0);

        foreach ($accounts->lazyById(200, 'users.id', 'id') as $account) {
            $facts = json_decode($account->coverage_snapshot ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $coverage = $facts === null ? null : (new AccountEntitlement)->newFromBuilder($facts);
            $plan = $entitlements->effectivePlan($coverage, $at);
            $limits = $entitlements->limitsAndCatalogue($plan);
            $transition = $this->transitionState($coverage, $entitlements, $at);
            $activeLimitApplies = $enforcement && $transition !== 'active';
            $totalExcess = max(0, $account->cards_total - $limits['creation_limit']);
            $activeExcess = max(0, $account->cards_non_archived - $limits['non_archived_limit']);
            $retention = $this->retentionState($account, $limits['non_archived_limit'], $activeLimitApplies);
            $coverageState = $this->coverageState($coverage, $plan, $at);

            $counts['accounts_total']++;
            $counts['plan_'.$plan->value]++;
            $counts['coverage_'.$coverageState]++;
            $counts['transition_'.$transition]++;
            $counts['retention_'.$retention]++;
            foreach (['cards_total', 'cards_archived', 'cards_non_archived', 'cards_published',
                'cards_published_archived', 'saved_slots', 'unique_selected_cards',
                'missing_selected_cards', 'foreign_selected_cards', 'archived_selected_cards'] as $key) {
                $counts[$key] += (int) $account->{$key};
            }

            $counts['cards_effectively_public'] += $activeLimitApplies
                ? count(array_filter(array_slice(
                    json_decode($account->ranked_publication, true, flags: JSON_THROW_ON_ERROR),
                    0,
                    $limits['non_archived_limit'],
                )))
                : $account->cards_published - $account->cards_published_archived;
            $counts['accounts_above_creation_limit'] += (int) ($totalExcess > 0);
            $counts['accounts_above_non_archived_limit'] += (int) ($activeExcess > 0);
            $counts['total_card_excess'] += $totalExcess;
            $counts['non_archived_card_excess'] += $activeExcess;
            $counts['accounts_creation_restricted'] += (int) ($enforcement && $account->cards_total >= $limits['creation_limit']);
            $counts['accounts_with_effective_archive_overflow'] += (int) ($activeLimitApplies && $activeExcess > 0);
            $counts['accounts_with_preferences'] += (int) ($account->saved_slots > 0);
            $counts['accounts_to_review'] += (int) ($totalExcess > 0 || $activeExcess > 0
                || $retention === 'review' || $coverageState === 'invalid');
        }

        $report = [
            'as_of_utc' => $at->toISOString(),
            'environment' => app()->environment(),
            'enforcement_enabled' => $enforcement,
            'snapshot' => 'Best effort: one coherent statement per batch, not a single database snapshot.',
            'policy' => 'Read-only. Quota excess is advisory, not an enforcement action. Effective public counts exclude archived, unpublished and, when applicable, out-of-rank cards.',
            'retention_policy' => 'None: zero selections. Partial: fewer than the smaller of available cards, allowance and supported slots. Complete: enough eligible selections. Review: missing, foreign, duplicate, archived or currently out-of-limit selections.',
        ];

        if ($this->option('json')) {
            $this->line(json_encode([...$report, 'counts' => $counts], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        } else {
            foreach ($report as $name => $value) {
                $this->line($name.': '.(is_bool($value) ? ($value ? 'true' : 'false') : $value));
            }
            $this->table(['Metric', 'Count'], array_map(null, array_keys($counts), array_values($counts)));
        }

        return self::SUCCESS;
    }

    private function coverageState(?AccountEntitlement $coverage, PlanId $plan, CarbonImmutable $at): string
    {
        if ($coverage === null) {
            return 'missing';
        }

        $start = $coverage->coverage_starts_at;
        $end = $coverage->paid_through_at;
        $failed = $coverage->failed_renewal_at;
        $grace = $coverage->grace_until_at;

        return match (true) {
            $coverage->revoked_at !== null => 'revoked',
            $coverage->suspended_at !== null => 'suspended',
            $plan === PlanId::Pro => $at < $end ? 'paid' : 'grace',
            ($start === null) !== ($end === null), $start !== null && $start >= $end,
            ($failed !== null || $grace !== null)
            && ($end === null || ! $failed?->equalTo($end) || ! $grace?->equalTo($end->utc()->addDays(7))) => 'invalid',
            $start === null => 'none',
            $at < $start => 'future',
            default => 'expired',
        };
    }

    private function transitionState(?AccountEntitlement $coverage, Entitlements $entitlements, CarbonImmutable $at): string
    {
        $end = $coverage?->transition_expires_at;

        return match (true) {
            $end === null => 'none',
            $entitlements->inTransition($coverage, $at) => 'active',
            $at < $end => 'scheduled',
            default => 'expired',
        };
    }

    private function retentionState(stdClass $account, int $limit, bool $activeLimitApplies): string
    {
        return match (true) {
            $account->saved_slots === 0 => 'none',
            $account->missing_selected_cards > 0, $account->foreign_selected_cards > 0,
            $account->archived_selected_cards > 0, $account->unique_selected_cards !== $account->saved_slots,
            $activeLimitApplies && $account->saved_slots > $limit => 'review',
            $account->saved_slots < min($account->cards_non_archived, $limit, CardAvailability::MAX_RETENTION_SELECTIONS) => 'partial',
            default => 'complete',
        };
    }
}
