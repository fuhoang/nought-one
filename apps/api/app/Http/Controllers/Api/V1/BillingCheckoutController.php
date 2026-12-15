<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Billing\TestCheckout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class BillingCheckoutController
{
    public function __invoke(Request $request, TestCheckout $checkout): JsonResponse
    {
        $actor = Auth::guard('web')->user();
        abort_unless($request->hasSession() && $actor !== null && $actor->is($request->user()), 401);
        abort_unless($request->isJson() && $request->query() === [], 422, 'Use a JSON Checkout selection.');

        return response()->json($checkout->create($actor, $request->all()))
            ->header('Cache-Control', 'no-store');
    }
}
