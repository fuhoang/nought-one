<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountEntitlementResource;
use App\Services\CardAvailability;
use App\Services\CardCapacity;
use App\Services\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AccountEntitlementController extends Controller
{
    public function __invoke(Request $request, CardAvailability $availability, CardCapacity $capacity, Entitlements $entitlements): JsonResponse
    {
        $at = CarbonImmutable::now('UTC');
        $snapshot = $availability->ownerSnapshot($request->user(), $at);
        $coverage = $snapshot['coverage'];
        $plan = $entitlements->effectivePlan($coverage, $at);
        $limits = $entitlements->limitsAndCatalogue($plan);
        $enforcement = $entitlements->enforcementEnabled();
        $noticesEnabled = (bool) config('entitlements.dashboard_transition_notices_enabled');
        $transitionStart = $coverage?->transition_starts_at;
        $transitionEnd = $coverage?->transition_expires_at;
        $transition = match (true) {
            $transitionEnd === null => 'none',
            $entitlements->inTransition($coverage, $at) => 'active',
            $at < $transitionEnd => 'scheduled',
            default => 'expired',
        };
        $showNotice = $noticesEnabled
            && $transitionStart !== null && $transitionEnd !== null && $transitionStart < $transitionEnd
            && $coverage->suspended_at === null && $coverage->revoked_at === null
            && ($enforcement || $transition === 'scheduled');

        return (new AccountEntitlementResource([
            'plan' => $plan->value,
            'enforcement_enabled' => $enforcement,
            'cards' => [
                'total' => $snapshot['total'],
                'non_archived' => $snapshot['non_archived'],
                'archived' => $snapshot['total'] - $snapshot['non_archived'],
                'creation_limit' => $limits['creation_limit'],
                'non_archived_limit' => $limits['non_archived_limit'],
                'can_create' => $capacity->canCreate($plan, $snapshot['total']),
            ],
            'transition' => [
                'status' => $transition,
                'expires_at' => $transitionEnd?->toISOString(),
                ...($showNotice ? ['notice_starts_at' => $transitionStart->toISOString()] : []),
            ],
            'features' => [
                ...array_fill_keys($entitlements->implementedFeatures(), true),
                ...array_fill_keys(['premium_templates', 'custom_accent', 'custom_qr_colors', 'company_logo_in_qr', 'extended_analytics', 'individual_link_performance'], $entitlements->hasEnforcedProAccess($coverage, $at)),
                'dashboard_transition_notices' => $noticesEnabled,
            ],
        ]))->response()->header('Cache-Control', 'private, no-store');
    }
}
