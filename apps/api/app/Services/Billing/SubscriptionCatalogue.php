<?php

namespace App\Services\Billing;

use App\Services\Entitlements;
use App\Support\PlanId;

final class SubscriptionCatalogue
{
    public const INTERVALS = ['month', 'year'];

    public function __construct(private Entitlements $entitlements) {}

    /** @return array{billing_available: false, plans: list<array<string, mixed>>} */
    public function publicPlans(): array
    {
        $stripe = $this->validatedStripeConfiguration();

        // Sandbox pricing is never advertised as a commercial offer.
        return $this->plans(($stripe['mode'] ?? null) === 'live' ? $stripe : null, false);
    }

    /** @return array{billing_available: bool, plans: list<array<string, mixed>>} */
    public function browserPlans(bool $checkoutEligible): array
    {
        if ($checkoutEligible && app()->environment('local', 'testing') && config('billing.checkout_enabled') === true) {
            $stripe = $this->validatedStripeConfiguration();
            if (($stripe['mode'] ?? null) === 'test') {
                return $this->plans($stripe, true);
            }
        }

        return $this->publicPlans();
    }

    /**
     * @param  array{currency: string, prices: array<string, array{amount_minor: int}>}|null  $stripe
     * @return array{billing_available: bool, plans: list<array<string, mixed>>}
     */
    private function plans(?array $stripe, bool $available): array
    {
        $plans = [];
        foreach (PlanId::cases() as $plan) {
            $allowances = $this->entitlements->limitsAndCatalogue($plan);
            foreach ($plan === PlanId::Free ? [null] : self::INTERVALS as $interval) {
                $price = $interval === null ? null : ($stripe['prices'][$interval] ?? null);
                $plans[] = [
                    'plan_id' => $plan->value,
                    'interval' => $interval,
                    'price' => $price === null ? null : [
                        'amount_minor' => $price['amount_minor'],
                        'currency' => strtoupper($stripe['currency']),
                    ],
                    'features' => [
                        'cards_total' => $allowances['creation_limit'],
                        'cards_non_archived' => $allowances['non_archived_limit'],
                        'templates' => $allowances['templates'],
                        'analytics_days' => $allowances['analytics_days'],
                    ],
                ];
            }
        }

        return ['billing_available' => $available, 'plans' => $plans];
    }

    /**
     * Validate local configuration only. Provider-side Price metadata verification is deferred.
     *
     * @return array{mode: 'test'|'live', account_id: string, currency: string, prices: array<string, array{price_id: string, amount_minor: int}>}|null
     */
    public function validatedStripeConfiguration(): ?array
    {
        $mode = config('billing.stripe.mode');
        if (config('billing.stripe.enabled') !== true || ! in_array($mode, ['test', 'live'], true)) {
            return null;
        }

        $settings = config('billing.stripe.'.$mode);
        if (! is_array($settings)) {
            return null;
        }

        $accountId = $settings['account_id'] ?? null;
        $secret = $settings['secret_key'] ?? null;
        $webhook = $settings['webhook_secret'] ?? null;
        $currency = StripeCurrency::fromConfiguration($settings['currency'] ?? null);
        $prices = $settings['approved_pro_prices'] ?? null;
        $otherMode = $mode === 'test' ? 'live' : 'test';
        if (! $this->matches($accountId, '/^acct_[a-zA-Z0-9]{1,95}$/D')
            || ! $this->matches($secret, '/^sk_'.$mode.'_[a-zA-Z0-9]+$/D')
            || ! $this->matches($webhook, '/^whsec_[a-zA-Z0-9]+$/D')
            || $webhook === config('billing.stripe.'.$otherMode.'.webhook_secret')
            || $currency === null
            || ! is_array($prices) || count($prices) !== count(self::INTERVALS)) {
            return null;
        }

        $approved = [];
        foreach (self::INTERVALS as $interval) {
            $price = $prices[$interval] ?? null;
            if (! is_array($price)) {
                return null;
            }
            $priceId = $price['price_id'] ?? null;
            $amount = $price['amount_minor'] ?? null;
            if (! $this->matches($priceId, '/^price_[a-zA-Z0-9]{1,94}$/D') || ! is_int($amount) || $amount <= 0
                || in_array($priceId, array_column($approved, 'price_id'), true)
                || $priceId === config('billing.stripe.'.$otherMode.'.approved_pro_prices.month.price_id')
                || $priceId === config('billing.stripe.'.$otherMode.'.approved_pro_prices.year.price_id')) {
                return null;
            }
            $approved[$interval] = ['price_id' => $priceId, 'amount_minor' => $amount];
        }

        return ['mode' => $mode, 'account_id' => $accountId, 'currency' => $currency, 'prices' => $approved];
    }

    private function matches(mixed $value, string $pattern): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }
}
