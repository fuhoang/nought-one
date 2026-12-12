<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingReconciliation;
use App\Services\Billing\StripeFixtureVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class BillingFixtureWebhookController extends Controller
{
    public function __invoke(Request $request, StripeFixtureVerifier $verifier, BillingReconciliation $billing): Response
    {
        $verifier->assertEnabled();
        abort_unless($request->isJson(), 415);
        $billing->reconcile([['body' => $request->getContent(), 'signature' => $request->header('Stripe-Signature', '')]], refresh: false);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
