<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BillingOverviewResource;
use App\Services\Billing\BillingOverview;
use App\Services\Billing\TestPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

final class BillingOverviewController extends Controller
{
    public function __invoke(Request $request, BillingOverview $overview, TestPortal $portal): JsonResponse
    {
        $user = $request->user();
        $actor = $request->hasSession() ? Auth::guard('web')->user() : null;
        $browserSession = $actor !== null && $actor->is($user);
        $portalAvailable = $browserSession && Route::has('api.v1.billing.portal')
            && $portal->isAvailable($actor);
        $hasBrowserCheckout = $browserSession && Route::has('api.v1.billing.checkout');

        return (new BillingOverviewResource($overview->forUser($user, $portalAvailable, $hasBrowserCheckout)))
            ->response()->header('Cache-Control', 'private, no-store');
    }
}
