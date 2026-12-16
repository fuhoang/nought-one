<?php

namespace App\Services\Billing;

use Carbon\CarbonImmutable;
use JsonException;

final class StripeTestWebhookVerifier
{
    public const MAX_BODY_BYTES = 262144;

    public static function enabled(): bool
    {
        return app()->environment('local', 'testing')
            && config('billing.test_webhooks_enabled') === true
            && config('billing.stripe.mode') === 'test';
    }

    public function verify(string $body, string $header): array
    {
        [$account, $secret] = $this->endpoint();

        abort_if(strlen($body) > self::MAX_BODY_BYTES || strlen($header) > 4096, 413);
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            abort_unless(preg_match('/^([a-z0-9]+)=([A-Za-z0-9]+)$/D', trim($part), $match), 400);
            if ($match[1] === 't') {
                abort_unless($timestamp === null && preg_match('/^[1-9][0-9]{0,9}$/D', $match[2]), 400);
                $timestamp = (int) $match[2];
            } elseif ($match[1] === 'v1') {
                abort_unless(preg_match('/^[a-f0-9]{64}$/D', $match[2]), 400);
                $signatures[] = $match[2];
            }
        }

        $now = CarbonImmutable::now('UTC')->timestamp;
        abort_unless($timestamp !== null && abs($now - $timestamp) <= 300 && $signatures !== [], 400);
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $valid = false;
        foreach ($signatures as $signature) {
            $valid = hash_equals($expected, $signature) || $valid;
        }
        abort_unless($valid, 400);

        try {
            $event = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(422);
        }

        abort_unless(is_array($event) && ($event['object'] ?? null) === 'event'
            && self::identifier($event['id'] ?? null, 'evt')
            && ($event['livemode'] ?? null) === false
            && ($event['api_version'] ?? null) === StripeTestGateway::API_VERSION
            && (! array_key_exists('account', $event) || $event['account'] === $account)
            && ! array_key_exists('context', $event)
            && is_int($event['created'] ?? null) && $event['created'] > 0 && $event['created'] <= $timestamp
            && is_string($event['type'] ?? null) && strlen($event['type']) <= 100
            && is_array($event['data']['object'] ?? null), 422);

        return ['account' => $account, 'event' => $event['id'], 'created' => $event['created'],
            'type' => $event['type'], 'object' => $event['data']['object']];
    }

    public static function identifier(mixed $value, string $prefix): bool
    {
        return is_string($value) && strlen($value) <= 100
            && preg_match('/^'.$prefix.'_[A-Za-z0-9]+$/D', $value) === 1;
    }

    /** @return array{string, string} */
    public function endpoint(): array
    {
        abort_unless(self::enabled(), 404);
        $secret = config('billing.stripe.test.webhook_secret');
        $account = config('billing.stripe.test.account_id');
        abort_unless(is_string($secret) && preg_match('/^whsec_[A-Za-z0-9_]{16,200}$/D', $secret)
            && $secret !== config('billing.stripe.live.webhook_secret')
            && $secret !== config('billing.fixture_secret')
            && self::identifier($account, 'acct')
            && $account !== config('billing.stripe.live.account_id')
            && $account !== config('billing.fixture_account'), 503);

        return [$account, $secret];
    }
}
