<?php

namespace App\Console\Commands;

use App\Services\Billing\BillingReconciliation;
use App\Services\Billing\StripeFixtureVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ReconcileBillingFixtures extends Command
{
    protected $signature = 'billing:reconcile-fixtures {file : Local JSON array of signed deliveries}';

    protected $description = 'Reconcile a single subscription from signed local test fixtures without network access';

    public function handle(BillingReconciliation $billing, StripeFixtureVerifier $verifier): int
    {
        try {
            $verifier->assertEnabled();
            $file = realpath($this->argument('file'));
            if ($file === false || ! is_file($file) || ! is_readable($file) || filesize($file) > 7_000_000) {
                $this->error('A readable local fixture file within the size limit is required.');

                return self::FAILURE;
            }
            $input = json_decode(file_get_contents($file, false, null, 0, 7_000_001), true, 32, JSON_THROW_ON_ERROR);
            $validated = Validator::make(['deliveries' => $input], [
                'deliveries' => ['required', 'array', 'list', 'min:1', 'max:100'],
                'deliveries.*' => ['required', 'array:body,signature'],
                'deliveries.*.body' => ['required', 'string'],
                'deliveries.*.signature' => ['required', 'string'],
            ])->validate();
            $this->line(json_encode($billing->reconcile($validated['deliveries']), JSON_THROW_ON_ERROR));
        } catch (ValidationException|JsonException) {
            $this->error('Invalid billing fixture.');

            return self::FAILURE;
        } catch (HttpExceptionInterface $exception) {
            $this->error(sprintf('Billing reconciliation rejected (%d). %s', $exception->getStatusCode(), $exception->getMessage()));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
