<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Billing\SubscriptionCatalogue;
use Illuminate\Http\JsonResponse;

final class BillingPlansController extends Controller
{
    public function __invoke(SubscriptionCatalogue $catalogue): JsonResponse
    {
        return response()->json($catalogue->publicPlans())->header('Cache-Control', 'no-store');
    }
}
