<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CardAnalyticsResource;
use App\Models\Card;
use App\Services\CardAnalytics;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CardAnalyticsController extends Controller
{
    public function __invoke(Request $request, Card $card, CardAnalytics $analytics, Entitlements $entitlements): CardAnalyticsResource
    {
        Gate::authorize('view', $card);
        $at = CarbonImmutable::now('UTC');
        $coverage = $request->user()->accountEntitlement()->first();
        $premium = $entitlements->hasEnforcedProAccess($coverage, $at);
        $options = $entitlements->limitsAndCatalogue($premium ? PlanId::Pro : PlanId::Free)['analytics_days'];
        $validated = $request->validate(['days' => ['sometimes', 'required', 'integer', Rule::in($options)]]);
        $report = $analytics->report($card, (int) ($validated['days'] ?? 7), $at, $premium);
        if ($premium) {
            $report['available_periods'] = $options;
            $report['premium_until'] = ($at < $coverage->paid_through_at
                ? $coverage->paid_through_at : $coverage->grace_until_at)->toISOString();
        }

        return new CardAnalyticsResource($report);
    }
}
