<?php

namespace App\Console\Commands;

use App\Services\Billing\BillingReconciliation;
use App\Services\Billing\StripeTestWebhookVerifier;
use Illuminate\Console\Command;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ReplayStripeTestWebhook extends Command
{
    protected $signature = 'billing:replay-test-webhook {event : Previously verified test event ID}';

    protected $description = 'Replay a stored Stripe test webhook without a provider request';

    public function handle(BillingReconciliation $billing, StripeTestWebhookVerifier $verifier): int
    {
        try {
            $outcome = $billing->replayTestWebhook($this->argument('event'), $verifier);
        } catch (HttpExceptionInterface $exception) {
            $this->error(sprintf('Webhook replay rejected (%d).', $exception->getStatusCode()));

            return self::FAILURE;
        } catch (PDOException) {
            $this->error('Webhook replay could not complete.');

            return self::FAILURE;
        }

        $this->line($outcome);

        return $outcome === 'pending' ? self::FAILURE : self::SUCCESS;
    }
}
