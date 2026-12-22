<?php

namespace App\Services\Billing;

use App\Models\User;
use App\Services\Entitlements;
use App\Support\PlanId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

final class BillingOverview
{
    public function __construct(
        private Entitlements $entitlements,
        private SubscriptionCatalogue $catalogue,
    ) {}

    /** @return array<string, mixed> */
    public function forUser(User $user, bool $portalAvailable, bool $hasBrowserCheckout): array
    {
        $at = CarbonImmutable::now('UTC');
        $coverage = $user->accountEntitlement()->first();
        $plan = $this->entitlements->effectivePlan($coverage, $at);
        $db = $user->getConnection();
        $customer = $db->table('billing_customers')->where('user_id', $user->getKey())->first();
        $subscriptions = $customer?->test_webhook_owned
            ? $db->table('billing_subscriptions')->where('billing_customer_id', $customer->id)->limit(2)->get()
            : collect();
        $subscription = $subscriptions->count() === 1 ? $subscriptions->first() : null;

        $billing = null;
        if ($subscription !== null) {
            $periods = $db->table('billing_periods')->where('billing_subscription_id', $subscription->id);
            $paid = (clone $periods)->where('verified_paid', true)
                ->orderByDesc('ends_at')->orderByDesc('starts_at')->orderBy('provider_invoice_id')
                ->first(['provider_invoice_id', 'starts_at', 'ends_at']);
            $end = $paid ? CarbonImmutable::parse($paid->ends_at)->utc() : null;
            $failed = $paid && $periods->where('starts_at', $paid->ends_at)
                ->where('failed_renewal', true)->where('verified_paid', false)->exists();
            $grace = $failed && $at >= $end
                && $coverage?->paid_through_at?->equalTo($end)
                && $coverage->failed_renewal_at?->equalTo($end)
                && $coverage->grace_until_at?->equalTo($end->addDays(7))
                && $plan === PlanId::Pro ? $coverage->grace_until_at : null;
            $status = $subscription->lifecycle_event_at !== null
                && in_array($subscription->status, [
                    'active', 'past_due', 'canceled', 'unpaid', 'incomplete', 'incomplete_expired', 'trialing', 'paused',
                ], true) ? $subscription->status : null;

            $billing = [
                'status' => $status,
                'cancel_at_period_end' => $status !== null && ! in_array($status, ['canceled', 'incomplete_expired'], true)
                    && $subscription->cancel_at_period_end === true,
                'paid_period_starts_at' => $paid ? CarbonImmutable::parse($paid->starts_at)->toISOString() : null,
                'paid_through_at' => $end?->toISOString(),
                'interval' => $paid ? $this->verifiedInterval($this->subscriptionReceipts($user, $customer, $subscription), $paid->provider_invoice_id) : null,
                'renewal_payment_failed' => (bool) $failed,
                'grace_until_at' => $grace?->toISOString(),
            ];
        }

        return [
            'effective_plan' => $plan->value,
            'enforcement_enabled' => $this->entitlements->enforcementEnabled(),
            'subscription' => $billing,
            'reconciliation' => match (true) {
                $subscriptions->count() > 1 => 'unavailable',
                $this->hasPendingPayment($user, $customer, $subscription, $at) => 'pending',
                default => 'none',
            },
            'management' => ['portal_available' => $portalAvailable],
            'catalogue' => $this->catalogue->browserPlans($hasBrowserCheckout && $customer === null
                && CheckoutPreflight::permitsCoverage($coverage, $plan)),
        ];
    }

    private function subscriptionReceipts(User $user, object $customer, object $subscription): Builder
    {
        return $user->getConnection()->table('stripe_test_webhook_events')
            ->where('provider_account_id', $customer->provider_account_id)
            ->where('facts->customer', $customer->provider_customer_id)
            ->where('facts->subscription', $subscription->provider_subscription_id)
            ->where('facts->price', $subscription->provider_price_id);
    }

    private function verifiedInterval(Builder $receipts, string $invoice): ?string
    {
        $intervals = $receipts->where('outcome', 'applied')
            ->whereIn('facts->type', ['invoice.paid', 'invoice.payment_succeeded'])
            ->where('facts->invoice', $invoice)
            ->selectRaw("facts->'terms'->>'interval' as interval")
            ->distinct()->limit(2)->pluck('interval');

        return $intervals->count() === 1 && in_array($intervals->first(), SubscriptionCatalogue::INTERVALS, true)
            ? $intervals->first() : null;
    }

    private function hasPendingPayment(User $user, ?object $customer, ?object $subscription, CarbonImmutable $at): bool
    {
        $db = $user->getConnection();
        $association = $db->table('test_checkouts as checkout')
            ->join('stripe_test_checkout_associations as association', function (JoinClause $join): void {
                $join->on('association.provider_session_id', '=', 'checkout.session_id')
                    ->on('association.checkout_attempt_id', '=', 'checkout.attempt_id')
                    ->on('association.user_id', '=', 'checkout.user_id')
                    ->on('association.provider_account_id', '=', 'checkout.stripe_account')
                    ->on('association.provider_customer_id', '=', 'checkout.customer_id')
                    ->on('association.provider_price_id', '=', 'checkout.price_id');
            })
            ->where('checkout.user_id', $user->getKey())->first(['association.*', 'checkout.expires_at as checkout_expires_at']);
        if ($association === null || ($customer !== null && (! $customer->test_webhook_owned
            || $customer->provider_account_id !== $association->provider_account_id
            || $customer->provider_customer_id !== $association->provider_customer_id))
            || ($subscription !== null && ($subscription->provider_subscription_id !== $association->provider_subscription_id
                || $subscription->provider_price_id !== $association->provider_price_id))) {
            return false;
        }

        // The reservation deadline bounds the initial pending display, not renewal evidence or retry eligibility.
        if ($subscription === null && $association->checkout_expires_at <= $at->timestamp) {
            return false;
        }
        if ($subscription?->lifecycle_event_at !== null && in_array($subscription->status, ['canceled', 'incomplete_expired'], true)) {
            return false;
        }

        if ($customer === null && $db->table('billing_customers')
            ->where('provider_account_id', $association->provider_account_id)
            ->where('provider_customer_id', $association->provider_customer_id)->exists()) {
            return false;
        }
        if ($subscription === null && $db->table('billing_subscriptions')
            ->where('provider_subscription_id', $association->provider_subscription_id)->exists()) {
            return false;
        }

        $pending = $this->subscriptionReceipts($user, $association, $association)
            ->where('outcome', 'pending')->whereIn('facts->type', ['invoice.paid', 'invoice.payment_succeeded'])
            ->whereRaw("jsonb_typeof(facts->'start') = 'number' and jsonb_typeof(facts->'end') = 'number'")
            ->whereRaw("facts->'start' > '0'::jsonb and facts->'end' > facts->'start'")
            ->whereRaw("facts->'end' > to_jsonb(cast(? as bigint))", [$at->timestamp])
            ->whereNotExists(fn (Builder $periods) => $periods->from('billing_periods')
                ->whereRaw("provider_invoice_id = (stripe_test_webhook_events.facts->>'invoice')"));

        if ($subscription !== null) {
            $pending->whereNotExists(fn (Builder $periods) => $periods->from('billing_periods')
                ->where('billing_subscription_id', $subscription->id)->where('verified_paid', true)
                ->whereRaw("to_jsonb(extract(epoch from starts_at)) <= stripe_test_webhook_events.facts->'start'")
                ->whereRaw("to_jsonb(extract(epoch from ends_at)) >= stripe_test_webhook_events.facts->'end'"));
        }

        return $pending->exists();
    }
}
