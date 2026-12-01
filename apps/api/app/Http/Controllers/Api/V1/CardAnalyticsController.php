<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CardAnalyticsResource;
use App\Models\Card;
use App\Services\CardAnalytics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CardAnalyticsController extends Controller
{
    public function __invoke(Request $request, Card $card, CardAnalytics $analytics): CardAnalyticsResource
    {
        Gate::authorize('view', $card);
        $validated = $request->validate(['days' => ['sometimes', 'required', 'integer', Rule::in([7, 30])]]);

        return new CardAnalyticsResource($analytics->report($card, (int) ($validated['days'] ?? 7)));
    }
}
