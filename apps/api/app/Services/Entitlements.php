<?php

namespace App\Services;

use App\Models\AccountEntitlement;
use App\Support\PlanId;
use Carbon\CarbonImmutable;

final class Entitlements
{
    public function effectivePlan(?AccountEntitlement $entitlement, CarbonImmutable $at): PlanId
    {
        if ($entitlement === null || $entitlement->suspended_at !== null || $entitlement->revoked_at !== null) {
            return PlanId::Free;
        }

        $startsAt = $entitlement->coverage_starts_at;
        $paidThrough = $entitlement->paid_through_at;
        if ($startsAt === null || $paidThrough === null || $startsAt >= $paidThrough || $at < $startsAt) {
            return PlanId::Free;
        }

        if ($at < $paidThrough) {
            return PlanId::Pro;
        }

        $graceDeadline = $paidThrough->utc()->addDays(7);
        if ($entitlement->failed_renewal_at?->equalTo($paidThrough)
            && $entitlement->grace_until_at?->equalTo($graceDeadline)
            && $at < $graceDeadline) {
            return PlanId::Pro;
        }

        return PlanId::Free;
    }

    public function canRemovePromotionalBranding(?AccountEntitlement $entitlement, CarbonImmutable $at): bool
    {
        return $this->hasEnforcedProAccess($entitlement, $at);
    }

    public function hasEnforcedProAccess(?AccountEntitlement $entitlement, CarbonImmutable $at): bool
    {
        return $this->enforcementEnabled() && $this->effectivePlan($entitlement, $at) === PlanId::Pro;
    }

    public function inTransition(?AccountEntitlement $entitlement, CarbonImmutable $at): bool
    {
        return $entitlement?->transition_starts_at !== null
            && $entitlement->transition_expires_at !== null
            && $at >= $entitlement->transition_starts_at
            && $at < $entitlement->transition_expires_at;
    }

    /** @return array{creation_limit: int, non_archived_limit: int, templates: list<string>, analytics_days: list<int>, planned_features: list<string>} */
    public function limitsAndCatalogue(PlanId $plan): array
    {
        return config('entitlements.plans.'.$plan->value);
    }

    /** @return list<string> */
    public function implementedFeatures(): array
    {
        return config('entitlements.implemented_features');
    }

    public function enforcementEnabled(): bool
    {
        return (bool) config('entitlements.enforcement_enabled');
    }
}
