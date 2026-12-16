<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingReconciliation;
use App\Services\Billing\StripeTestWebhookFacts;
use App\Services\Billing\StripeTestWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StripeTestWebhookController extends Controller
{
    public function __invoke(Request $request, StripeTestWebhookVerifier $verifier, StripeTestWebhookFacts $adapter, BillingReconciliation $billing): Response
    {
        try {
            abort_unless(StripeTestWebhookVerifier::enabled(), 404);
            abort_unless($request->isJson(), 415);
            $stream = $request->getContent(true);
            $body = stream_get_contents($stream, StripeTestWebhookVerifier::MAX_BODY_BYTES + 1);
            abort_if($body === false, 400);
            $event = $verifier->verify($body, $request->header('Stripe-Signature', ''));
            $outcome = $billing->reconcileTestWebhook($adapter->normalize($event), hash('sha256', $body));
            $status = $outcome === 'pending' ? 503 : 204;
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();
        } catch (PDOException) {
            // Database exceptions can include bound event data.
            $status = 503;
        }

        return response('', $status)->header('Cache-Control', 'no-store');
    }
}
