<?php

namespace App\Services\Billing;

use Illuminate\Support\Str;

final class StripeTestWebhookFacts
{
    public function normalize(array $event): array
    {
        $object = $event['object'];
        unset($event['object']);
        abort_unless(($object['livemode'] ?? null) === false
            && StripeTestWebhookVerifier::identifier($object['customer'] ?? null, 'cus'), 422);
        $event['customer'] = $object['customer'];

        return match ($event['type']) {
            'checkout.session.completed' => $event + $this->checkout($object),
            'customer.subscription.created', 'customer.subscription.updated',
            'customer.subscription.deleted' => $event + $this->subscription($object, $event['type']),
            'invoice.paid', 'invoice.payment_succeeded',
            'invoice.payment_failed' => $event + $this->invoice($object, $event['type']),
            default => abort(422),
        };
    }

    private function checkout(array $object): array
    {
        $session = $object['id'] ?? null;
        $attempt = $object['client_reference_id'] ?? null;
        abort_unless(($object['object'] ?? null) === 'checkout.session'
            && ($object['mode'] ?? null) === 'subscription'
            && ($object['status'] ?? null) === 'complete'
            && is_string($session) && preg_match('/^cs_test_[A-Za-z0-9]{1,200}$/D', $session)
            && is_string($attempt) && Str::isUuid($attempt)
            && StripeTestWebhookVerifier::identifier($object['subscription'] ?? null, 'sub'), 422);

        $fact = ['session' => $session, 'attempt' => $attempt, 'subscription' => $object['subscription']];
        if (array_key_exists('line_items', $object)) {
            $item = $this->singleItem($object['line_items']);
            abort_unless(($item['quantity'] ?? null) === 1, 422);
            $fact['terms'] = $this->approvedPrice($item['price'] ?? null);
        }

        return $fact;
    }

    private function subscription(array $object, string $type): array
    {
        abort_unless(($object['object'] ?? null) === 'subscription'
            && StripeTestWebhookVerifier::identifier($object['id'] ?? null, 'sub')
            && in_array($object['status'] ?? null,
                ['incomplete', 'incomplete_expired', 'trialing', 'active', 'past_due', 'unpaid', 'canceled', 'paused'], true)
            && is_bool($object['cancel_at_period_end'] ?? null)
            && ($type !== 'customer.subscription.deleted' || $object['status'] === 'canceled'), 422);

        $item = $this->singleItem($object['items'] ?? null);
        abort_unless(($item['object'] ?? null) === 'subscription_item'
            && ($item['subscription'] ?? null) === $object['id']
            && ($item['quantity'] ?? null) === 1, 422);
        $terms = $this->approvedPrice($item['price'] ?? null);

        return [
            'subscription' => $object['id'],
            'price' => $terms['id'], 'terms' => $terms,
            'status' => $object['status'],
            'cancel_at_period_end' => $object['cancel_at_period_end'],
        ];
    }

    private function invoice(array $object, string $type): array
    {
        $paid = $type !== 'invoice.payment_failed';
        abort_unless(($object['object'] ?? null) === 'invoice'
            && StripeTestWebhookVerifier::identifier($object['id'] ?? null, 'in')
            && StripeTestWebhookVerifier::identifier($object['subscription'] ?? null, 'sub')
            && in_array($object['billing_reason'] ?? null, ['subscription_create', 'subscription_cycle'], true)
            && ($object['collection_method'] ?? null) === 'charge_automatically'
            && ($object['paid'] ?? null) === $paid
            && ($object['status'] ?? null) === ($paid ? 'paid' : 'open')
            && ($object['paid_out_of_band'] ?? null) === false, 422);
        abort_if($paid && (! StripeTestWebhookVerifier::identifier($object['payment_intent'] ?? null, 'pi')
            || ! StripeTestWebhookVerifier::identifier($object['charge'] ?? null, 'ch')), 422);

        $line = $this->singleItem($object['lines'] ?? null);
        $price = $this->approvedPrice($line['price'] ?? null);
        $starts = $line['period']['start'] ?? null;
        $ends = $line['period']['end'] ?? null;
        abort_unless(is_int($starts) && is_int($ends) && $starts > 0 && $ends <= 9999999999, 422);
        [$minDays, $maxDays] = $price['interval'] === 'month' ? [27, 32] : [364, 367];
        $duration = $ends - $starts;

        abort_unless(($line['object'] ?? null) === 'line_item' && ($line['type'] ?? null) === 'subscription'
            && ($line['subscription'] ?? null) === $object['subscription']
            && ($line['proration'] ?? null) === false && ($line['quantity'] ?? null) === 1
            && ($line['currency'] ?? null) === $price['currency']
            && ($object['currency'] ?? null) === $price['currency']
            && ($line['amount'] ?? null) === $price['amount']
            && ($object['amount_due'] ?? null) === $price['amount']
            && ($object['amount_paid'] ?? null) === ($paid ? $price['amount'] : 0)
            && ($object['amount_remaining'] ?? null) === ($paid ? 0 : $price['amount'])
            && $duration >= $minDays * 86400 && $duration <= $maxDays * 86400, 422);

        return [
            'subscription' => $object['subscription'], 'invoice' => $object['id'],
            'price' => $price['id'], 'terms' => $price, 'start' => $starts, 'end' => $ends,
            'paid' => $paid, 'failed_renewal' => ! $paid && $object['billing_reason'] === 'subscription_cycle',
        ];
    }

    private function singleItem(mixed $list): array
    {
        $items = $list['data'] ?? null;
        abort_unless(($list['object'] ?? null) === 'list' && ($list['has_more'] ?? null) === false
            && is_array($items) && array_is_list($items) && count($items) === 1 && is_array($items[0]), 422);

        return $items[0];
    }

    private function approvedPrice(mixed $price): array
    {
        abort_unless(is_array($price) && ($price['object'] ?? null) === 'price'
            && ($price['livemode'] ?? null) === false && ($price['type'] ?? null) === 'recurring'
            && StripeTestWebhookVerifier::identifier($price['id'] ?? null, 'price')
            && ($price['recurring']['interval_count'] ?? null) === 1
            && ($price['recurring']['usage_type'] ?? null) === 'licensed', 422);
        $interval = $price['recurring']['interval'] ?? null;
        abort_unless(in_array($interval, ['month', 'year'], true), 422);
        $terms = [
            'id' => $price['id'], 'interval' => $interval,
            'currency' => $price['currency'] ?? null, 'amount' => $price['unit_amount'] ?? null,
        ];
        $this->assertApprovedTerms($terms);

        return $terms;
    }

    public function assertApprovedTerms(array $terms): void
    {
        $interval = $terms['interval'];
        abort_unless(in_array($interval, ['month', 'year'], true), 422);
        $approved = config('billing.stripe.test.approved_pro_prices.'.$interval);
        $currency = config('billing.stripe.test.currency');
        $amount = $approved['amount_minor'] ?? null;
        abort_unless(is_string($currency) && preg_match('/^[a-z]{3}$/D', $currency)
            && is_int($amount) && $amount > 0 && $terms['currency'] === $currency
            && $terms['amount'] === $amount && ($approved['price_id'] ?? null) === $terms['id'], 422);
    }
}
