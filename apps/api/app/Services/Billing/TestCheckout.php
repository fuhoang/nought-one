<?php

namespace App\Services\Billing;

use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

final class TestCheckout
{
    public function __construct(
        private CheckoutPreflight $preflight,
        private SubscriptionCatalogue $catalogue,
        private StripeTestGateway $stripe,
    ) {}

    public function create(User $actor, array $selection): array
    {
        abort_unless(app()->environment('local', 'testing') && config('billing.checkout_enabled') === true, 404);
        abort_unless(config('billing.stripe.mode') === 'test', 503);

        $approved = $this->preflight->prepare($actor, $selection, CarbonImmutable::now());
        $configuration = $this->catalogue->validatedStripeConfiguration();
        abort_unless(($configuration['mode'] ?? null) === 'test', 503);
        $secret = config('billing.stripe.test.secret_key');
        $recheck = function () use ($actor, $selection, $approved, $configuration, $secret): void {
            abort_unless($this->preflight->prepare($actor, $selection, CarbonImmutable::now()) === $approved
                && $this->catalogue->validatedStripeConfiguration() === $configuration
                && config('billing.stripe.test.secret_key') === $secret, 503);
        };

        $account = $this->stripe->request('/account');
        abort_unless(($account['id'] ?? null) === $approved['provider_account_id'], 503);

        $row = $this->slot($actor)->first();
        abort_if($row !== null && $row->stripe_account !== $approved['provider_account_id'], 409);

        if ($row?->session_id !== null) {
            $session = $this->stripe->request('/checkout/sessions/'.$row->session_id);
            $this->validateSession($session, $row, $row->customer_id);
            abort_unless($session['id'] === $row->session_id, 503);

            if ($session['status'] !== 'expired') {
                abort_unless($row->price_id === $approved['price_id'], 409);
                $recheck();

                return $this->checkoutResponse($session);
            }
        } elseif ($row !== null) {
            $this->checkPending($row, $approved);
        }

        $this->validatePrice($approved, $configuration);
        $recheck();

        if ($row === null) {
            $row = $this->reserve($actor, $approved, $recheck);
        } elseif ($row->session_id !== null) {
            $this->slot($actor)->where('attempt_id', $row->attempt_id)->update(
                $this->newAttempt($approved['price_id'])
            );
            $row = $this->slot($actor)->first();
        }

        abort_unless($row !== null && $row->stripe_account === $approved['provider_account_id'], 409);
        $this->checkPending($row, $approved);
        $recheck();
        $customerId = $row->customer_id ?? $this->createCustomer($actor, $row);

        $recheck();
        abort_if(time() >= $row->expires_at - 3600, 409, 'Checkout requires reconciliation.');
        // Keep the original Stripe payload for legacy UUIDv4 attempts so idempotent replays still work.
        $returnBase = Str::isUuid($row->attempt_id, 7) ? 'http://localhost:3000/dashboard/billing' : null;
        $session = $this->stripe->request('/checkout/sessions', [
            'mode' => 'subscription',
            'customer' => $customerId,
            'client_reference_id' => $row->attempt_id,
            'line_items' => [['price' => $row->price_id, 'quantity' => 1]],
            'expires_at' => $row->expires_at,
            'success_url' => $returnBase === null ? 'http://localhost:3000/' : $returnBase.'?checkout=returned',
            'cancel_url' => $returnBase === null ? 'http://localhost:3000/' : $returnBase.'?checkout=cancelled',
        ], 'nought-checkout-'.$row->attempt_id);

        $this->validateSession($session, $row, $customerId);
        $this->persistIdentifier($actor, $row, 'session_id', $session['id']);

        return $this->checkoutResponse($session);
    }

    private function checkPending(stdClass $row, array $approved): void
    {
        abort_unless($row->price_id === $approved['price_id'], 409, 'Another Checkout selection is reserved.');
        abort_if(time() >= $row->expires_at - 3600, 409, 'Checkout requires reconciliation.');
    }

    private function reserve(User $actor, array $approved, Closure $recheck): stdClass
    {
        $connection = $actor->getConnection();

        return $connection->transaction(function () use ($actor, $approved, $recheck): stdClass {
            abort_unless(User::on($actor->getConnectionName())->whereKey($actor->getKey())->lockForUpdate()->first(), 401);
            $recheck();
            $row = $this->slot($actor)->first();

            if ($row === null) {
                $this->slot($actor)->insert([
                    'user_id' => $actor->getKey(),
                    'stripe_account' => $approved['provider_account_id'],
                    ...$this->newAttempt($approved['price_id']),
                ]);
                $row = $this->slot($actor)->first();
            }

            return $row;
        });
    }

    private function newAttempt(string $priceId): array
    {
        return [
            'attempt_id' => (string) Str::uuid7(),
            'price_id' => $priceId,
            'expires_at' => time() + 7200,
            'session_id' => null,
        ];
    }

    private function slot(User $actor): Builder
    {
        return $actor->getConnection()->table('test_checkouts')->where('user_id', $actor->getKey());
    }

    private function validatePrice(array $approved, array $configuration): void
    {
        $price = $this->stripe->request('/prices/'.$approved['price_id']);
        abort_unless(($price['id'] ?? null) === $approved['price_id']
            && ($price['livemode'] ?? null) === false
            && ($price['active'] ?? null) === true
            && ($price['type'] ?? null) === 'recurring'
            && ($price['currency'] ?? null) === $configuration['currency']
            && ($price['unit_amount'] ?? null) === $configuration['prices'][$approved['interval']]['amount_minor']
            && data_get($price, 'recurring.interval') === $approved['interval']
            && data_get($price, 'recurring.interval_count') === 1
            && data_get($price, 'recurring.usage_type') === 'licensed'
            && ($price['billing_scheme'] ?? null) === 'per_unit', 503);
    }

    private function createCustomer(User $actor, stdClass $row): string
    {
        $customer = $this->stripe->request('/customers', [
            'metadata' => ['nought_account' => $actor->getKey(), 'nought_reservation' => $row->attempt_id],
        ], 'nought-customer-'.$row->attempt_id);

        abort_unless(($customer['livemode'] ?? null) === false
            && $this->validId($customer['id'] ?? null, 'cus_')
            && data_get($customer, 'metadata.nought_account') === $actor->getKey()
            && data_get($customer, 'metadata.nought_reservation') === $row->attempt_id, 503);

        $this->persistIdentifier($actor, $row, 'customer_id', $customer['id']);

        return $customer['id'];
    }

    private function persistIdentifier(User $actor, stdClass $row, string $column, string $id): void
    {
        try {
            $slot = $this->slot($actor)->where('attempt_id', $row->attempt_id);
            (clone $slot)->whereNull($column)->update([$column => $id]);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Provider identifier requires reconciliation.');
        }

        abort_unless($slot->value($column) === $id, 409);
    }

    private function validateSession(array $session, stdClass $row, string $customerId): void
    {
        abort_unless(($session['livemode'] ?? null) === false
            && $this->validId($session['id'] ?? null, 'cs_test_')
            && ($session['mode'] ?? null) === 'subscription'
            && ($session['customer'] ?? null) === $customerId
            && ($session['client_reference_id'] ?? null) === $row->attempt_id
            && ($session['expires_at'] ?? null) === (int) $row->expires_at
            && in_array($session['status'] ?? null, ['open', 'complete', 'expired'], true), 503);
    }

    private function checkoutResponse(array $session): array
    {
        abort_unless($session['status'] === 'open' && $session['expires_at'] > time(), 409);
        $url = $session['url'] ?? null;
        abort_unless(is_string($url) && preg_match(
            '~^https://checkout\.stripe\.com/c/pay/'.preg_quote($session['id'], '~').'(?:#[A-Za-z0-9%._\x7E!$&\'()*+,;=:@/?-]+)?$~D',
            $url
        ), 503);

        return ['url' => $url, 'session_id' => $session['id'], 'expires_at' => $session['expires_at']];
    }

    private function validId(mixed $id, string $prefix): bool
    {
        return is_string($id) && preg_match('/^'.$prefix.'[a-zA-Z0-9]{1,200}$/D', $id) === 1;
    }
}
