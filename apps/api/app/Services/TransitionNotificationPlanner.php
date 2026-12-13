<?php

namespace App\Services;

use App\Models\AccountEntitlement;
use App\Support\AppliedTransition;
use App\Support\ApprovedTransitionWindow;
use App\Support\TransitionApprovalAuthority;
use App\Support\TransitionMilestone;
use Carbon\CarbonImmutable;
use RuntimeException;

final class TransitionNotificationPlanner
{
    public function __construct(private ?TransitionApprovalAuthority $authority = null) {}

    /**
     * Pass only this account's ledger IDs. The candidate approval must be independently confirmed.
     *
     * @param  list<string>  $recordedIds
     * @return array<string, array{state: 'planned'|'obsolete'|'already_recorded', milestone?: TransitionMilestone, trigger_at?: CarbonImmutable}>
     */
    public function plan(
        AccountEntitlement $entitlement,
        CarbonImmutable $at,
        ?ApprovedTransitionWindow $approval = null,
        array $recordedIds = [],
        ?AppliedTransition $applied = null,
    ): array {
        if (config('transition-notifications.planning_enabled') !== true) {
            return [];
        }

        $result = array_fill_keys($recordedIds, ['state' => 'obsolete']);
        if ($approval === null || ! $approval->matches($entitlement, $at)) {
            return $result;
        }

        try {
            $current = $this->authority?->currentActiveApproval($entitlement->user_id, $at);
        } catch (RuntimeException) {
            return $result;
        }

        if ($current?->fingerprint() !== $approval->fingerprint()) {
            return $result;
        }

        $minutes = config('transition-notifications.candidate_window_minutes');
        $leadDays = config('transition-notifications.lead_days');
        if (! is_int($minutes) || $minutes < 1 || $minutes > 1440 || ! is_array($leadDays)) {
            return $result;
        }

        foreach (TransitionMilestone::cases() as $milestone) {
            if ($milestone === TransitionMilestone::Applied) {
                if (! $applied?->confirms($approval, $at)) {
                    continue;
                }
                $trigger = $applied->appliedAt->utc();
            } else {
                $days = $leadDays[$milestone->value] ?? null;
                if (! is_int($days) || $days < 1 || $days > 365) {
                    continue;
                }
                $trigger = $approval->expiresAt->utc()->subDays($days);
                if ($trigger < $approval->startsAt || $trigger < $approval->approvedAt) {
                    continue;
                }
            }

            $id = $approval->notificationId($milestone);
            if (isset($result[$id])) {
                $state = 'already_recorded';
            } elseif ($at >= $trigger && $at < $trigger->addMinutes($minutes)) {
                $state = 'planned';
            } else {
                continue;
            }

            $result[$id] = ['state' => $state, 'milestone' => $milestone, 'trigger_at' => $trigger];
        }

        return $result;
    }
}
