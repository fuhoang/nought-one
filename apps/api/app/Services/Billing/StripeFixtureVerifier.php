<?php

namespace App\Services\Billing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class StripeFixtureVerifier
{
    public const API_VERSION = '2024-06-20';

    private const TOLERANCE_SECONDS = 300;

    public function assertEnabled(): void
    {
        abort_unless(app()->environment('testing') && config('billing.fixture_intake_enabled'), 404);
    }

    /** @return array<string, bool|int|string> */
    public function verify(string $body, string $signature, CarbonImmutable $at): array
    {
        $this->assertEnabled();
        abort_if(strlen($body) > 65536 || strlen($signature) > 2048, 413);

        $secret = config('billing.fixture_secret');
        $account = config('billing.fixture_account');
        abort_unless(is_string($secret) && strlen($secret) >= 32
            && is_string($account) && preg_match('/^acct_[A-Za-z0-9]{1,95}$/D', $account), 503);

        $fields = [];
        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $fields[$key][] = $value;
        }

        $timestamps = $fields['t'] ?? [];
        abort_unless(count($timestamps) === 1 && preg_match('/^[1-9][0-9]{0,10}$/D', $timestamps[0])
            && abs($at->timestamp - (int) $timestamps[0]) <= self::TOLERANCE_SECONDS, 400, 'Invalid billing signature.');
        $expected = hash_hmac('sha256', $timestamps[0].'.'.$body, $secret);
        $matched = false;
        foreach ($fields['v1'] ?? [] as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }
        abort_unless($matched, 400, 'Invalid billing signature.');

        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(422, 'Invalid billing fixture.');
        }
        abort_unless(is_array($event) && ($event['livemode'] ?? null) === false
            && ($event['account'] ?? null) === $account, 422, 'Unexpected billing context.');

        $envelope = Validator::make($event, [
            'object' => ['required', 'in:event'],
            'api_version' => ['required', Rule::in([self::API_VERSION])],
            'id' => ['required', 'string', 'regex:/^evt_[A-Za-z0-9_]{1,96}$/D'],
            'created' => ['required', 'integer', 'min:1', 'max:'.$at->addSeconds(self::TOLERANCE_SECONDS)->timestamp],
            'type' => ['required', Rule::in(['invoice.payment_succeeded', 'invoice.payment_failed', 'customer.subscription.updated', 'customer.subscription.deleted'])],
            'data.object' => ['required', 'array'],
        ])->validate();
        $type = $envelope['type'];
        $object = $envelope['data']['object'];
        $fact = [
            'account' => $account,
            'event' => $envelope['id'],
            'created' => (int) $envelope['created'],
            'type' => $type,
        ];

        abort_unless(($object['livemode'] ?? null) === false, 422, 'Unexpected billing mode.');
        if (str_starts_with($type, 'invoice.')) {
            return $fact + $this->invoice($object, $type === 'invoice.payment_succeeded');
        }

        $subscription = Validator::make($object, [
            'object' => ['required', 'in:subscription'],
            'id' => ['required', 'string', 'regex:/^sub_[A-Za-z0-9]{1,96}$/D'],
            'customer' => ['required', 'string', 'regex:/^cus_[A-Za-z0-9]{1,96}$/D'],
            'status' => ['required', Rule::in(['incomplete', 'incomplete_expired', 'trialing', 'active', 'past_due', 'canceled', 'unpaid', 'paused'])],
            'cancel_at_period_end' => ['present', 'boolean:strict'],
        ])->validate();
        abort_if($type === 'customer.subscription.deleted' && $subscription['status'] !== 'canceled', 422);

        return $fact + [
            'customer' => $subscription['customer'],
            'subscription' => $subscription['id'],
            'status' => $subscription['status'],
            'cancel_at_period_end' => $subscription['cancel_at_period_end'],
        ];
    }

    /** @return array<string, bool|int|string> */
    private function invoice(array $object, bool $paid): array
    {
        $invoice = Validator::make($object, [
            'object' => ['required', 'in:invoice'],
            'id' => ['required', 'string', 'regex:/^in_[A-Za-z0-9]{1,97}$/D'],
            'customer' => ['required', 'string', 'regex:/^cus_[A-Za-z0-9]{1,96}$/D'],
            'subscription' => ['required', 'string', 'regex:/^sub_[A-Za-z0-9]{1,96}$/D'],
            'billing_reason' => ['required', 'in:subscription_create,subscription_cycle'],
            'collection_method' => ['required', 'in:charge_automatically'],
            'lines.has_more' => ['present', 'boolean:strict'],
            'lines.data' => ['required', 'array', 'list', 'size:1'],
            'lines.data.0.type' => ['required', 'in:subscription'],
            'lines.data.0.subscription' => ['required', 'same:subscription'],
            'lines.data.0.proration' => ['present', 'boolean:strict'],
            'lines.data.0.price.id' => ['required', 'string', 'regex:/^price_[A-Za-z0-9]{1,94}$/D'],
            'lines.data.0.period.start' => ['required', 'integer', 'between:1,4102444800'],
            'lines.data.0.period.end' => ['required', 'integer', 'gt:lines.data.0.period.start', 'max:4102444800'],
        ])->validate();
        abort_unless($paid
            ? ($object['paid'] ?? null) === true && ($object['status'] ?? null) === 'paid'
                && is_int($object['amount_paid'] ?? null) && $object['amount_paid'] > 0
            : ($object['paid'] ?? null) === false && ($object['status'] ?? null) === 'open', 422, 'Unverified invoice state.');

        $line = $invoice['lines']['data'][0];
        abort_if($invoice['lines']['has_more'] || $line['proration'], 422, 'Unsupported invoice lines.');

        return [
            'customer' => $invoice['customer'],
            'subscription' => $invoice['subscription'],
            'invoice' => $invoice['id'],
            'price' => $line['price']['id'],
            'start' => (int) $line['period']['start'],
            'end' => (int) $line['period']['end'],
            'paid' => $paid,
            'failed_renewal' => ! $paid && $invoice['billing_reason'] === 'subscription_cycle',
        ];
    }
}
