<?php

namespace App\Services\Billing;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class TestPortal
{
    private const RETURN_URL = 'http://localhost:3000/';

    public function __construct(private StripeTestGateway $stripe) {}

    public function isAvailable(User $actor): bool
    {
        try {
            [$account, , $secret] = $this->configuration();
            if (! is_string($secret) || ! preg_match('/^sk_test_[a-zA-Z0-9]+$/D', $secret)) {
                return false;
            }
            $this->customerId($actor, $account);

            return true;
        } catch (HttpException) {
            return false;
        }
    }

    public function create(User $actor): string
    {
        [$account, $configuration, $secret] = $this->configuration();
        $id = $this->customerId($actor, $account);
        $recheck = function () use ($actor, $account, $configuration, $secret, $id): void {
            abort_unless(config('billing.stripe.test.secret_key') === $secret
                && config('billing.stripe.test.account_id') === $account
                && config('billing.portal_configuration') === $configuration
                && $this->customerId($actor, $account) === $id, 409);
        };

        $provider = $this->stripe->portalRequest('/account');
        abort_unless(($provider['object'] ?? null) === 'account' && ($provider['id'] ?? null) === $account, 503);
        $recheck();
        $customer = $this->stripe->portalRequest('/customers/'.$id);
        abort_unless(($customer['object'] ?? null) === 'customer'
            && ($customer['id'] ?? null) === $id && ($customer['livemode'] ?? null) === false
            && ! array_key_exists('deleted', $customer)
            && data_get($customer, 'metadata.nought_account') === $actor->getKey()
            && Str::isUuid(data_get($customer, 'metadata.nought_reservation')), 503);

        $recheck();
        $session = $this->stripe->portalRequest('/billing_portal/sessions', [
            'customer' => $id,
            'configuration' => $configuration,
            'return_url' => self::RETURN_URL,
        ]);
        $url = $session['url'] ?? null;
        abort_unless(($session['object'] ?? null) === 'billing_portal.session'
            && is_string($session['id'] ?? null) && preg_match('/^bps_[A-Za-z0-9]{1,200}$/D', $session['id'])
            && ($session['livemode'] ?? null) === false && ($session['customer'] ?? null) === $id
            && ($session['configuration'] ?? null) === $configuration
            && ($session['return_url'] ?? null) === self::RETURN_URL
            && is_string($url) && preg_match('~^https://billing\.stripe\.com/p/session/test_[A-Za-z0-9_-]{1,512}$~D', $url), 503);
        $recheck();

        return $url;
    }

    /** @return array{string, string, mixed} */
    private function configuration(): array
    {
        abort_unless(app()->environment('local', 'testing') && config('billing.portal_enabled') === true, 404);
        $account = config('billing.stripe.test.account_id');
        $configuration = config('billing.portal_configuration');
        $secret = config('billing.stripe.test.secret_key');
        abort_unless(config('billing.stripe.mode') === 'test'
            && is_string($account) && preg_match('/^acct_[A-Za-z0-9]{1,95}$/D', $account)
            && is_string($configuration) && preg_match('/^bpc_[A-Za-z0-9]{1,200}$/D', $configuration)
            && $secret !== config('billing.stripe.live.secret_key'), 503);

        return [$account, $configuration, $secret];
    }

    private function customerId(User $actor, string $account): string
    {
        abort_unless($actor->exists && ! $actor->isDirty($actor->getKeyName())
            && ($current = $actor->fresh()) !== null && (int) $current->auth_version === (int) $actor->auth_version, 401);
        $coverage = $actor->accountEntitlement()->first();
        abort_if($coverage?->suspended_at !== null || $coverage?->revoked_at !== null, 409);
        $db = $actor->getConnection();
        $row = $db->table('test_checkouts')->where('user_id', $actor->getKey())->first();
        abort_unless($row && $row->stripe_account === $account && is_string($row->customer_id)
            && preg_match('/^cus_[A-Za-z0-9]{1,200}$/D', $row->customer_id), 409);
        // The first verified invoice provisions this mapping. A reservation alone is not enough.
        abort_unless($db->table('billing_customers as customer')
            ->join('billing_subscriptions as subscription', 'subscription.billing_customer_id', '=', 'customer.id')
            ->join('stripe_test_checkout_associations as association', 'association.provider_subscription_id', '=', 'subscription.provider_subscription_id')
            ->where([
                'customer.user_id' => $actor->getKey(),
                'customer.test_webhook_owned' => true,
                'customer.provider_account_id' => $account,
                'customer.provider_customer_id' => $row->customer_id,
                'association.checkout_attempt_id' => $row->attempt_id,
                'association.provider_session_id' => $row->session_id,
                'association.provider_price_id' => $row->price_id,
            ])
            ->whereColumn([
                ['association.user_id', '=', 'customer.user_id'],
                ['association.provider_account_id', '=', 'customer.provider_account_id'],
                ['association.provider_customer_id', '=', 'customer.provider_customer_id'],
                ['association.provider_price_id', '=', 'subscription.provider_price_id'],
            ])
            ->whereExists(fn (Builder $periods) => $periods->from('billing_periods')
                ->whereColumn('billing_periods.billing_subscription_id', 'subscription.id')->where('verified_paid', true))
            ->exists(), 409);

        return $row->customer_id;
    }
}
