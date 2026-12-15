<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class StripeTestGateway
{
    public function request(string $path, array $parameters = [], ?string $key = null): array
    {
        $secret = config('billing.stripe.test.secret_key');
        abort_unless(config('billing.checkout_enabled') === true
            && app()->environment('local', 'testing')
            && config('billing.stripe.mode') === 'test'
            && is_string($secret) && preg_match('/^sk_test_[a-zA-Z0-9]+$/D', $secret), 503);

        $client = Http::baseUrl('https://api.stripe.com/v1')
            ->acceptJson()->asForm()->withToken($secret)
            ->withHeaders(['Stripe-Version' => '2025-02-24.acacia'])
            ->withoutRedirecting()->connectTimeout(3)->timeout(8);

        try {
            $response = $key === null
                ? $client->get($path)
                : $client->withHeaders(['Idempotency-Key' => $key])->post($path, $parameters);
        } catch (ConnectionException) {
            abort(503, 'Sandbox billing provider unavailable.');
        }

        abort_unless($response->successful() && is_array($response->json()), 503, 'Sandbox billing provider unavailable.');

        return $response->json();
    }
}
