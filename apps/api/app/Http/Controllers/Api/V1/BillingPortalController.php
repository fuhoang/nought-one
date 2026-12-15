<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Billing\TestPortal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class BillingPortalController
{
    public function __invoke(Request $request, TestPortal $portal): JsonResponse
    {
        $actor = Auth::guard('web')->user();
        abort_unless($request->hasSession() && $actor !== null && $actor->is($request->user()), 401);
        abort_unless($request->query() === [] && $request->all() === []
            && ($request->getContent() === '' || ($request->isJson() && preg_match('/^\s*(?:\{\s*\}|\[\s*\])\s*$/D', $request->getContent()))), 422);

        return response()->json(['url' => $portal->create($actor)])->header('Cache-Control', 'no-store');
    }
}
