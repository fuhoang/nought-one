<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class StripeTestGateway
{
    public const API_VERSION = '2025-02-24.acacia';

    public function request(string $path, array $parameters = [], ?string $key = null): array
    {
        return $this->send($path, $parameters, $key, false);
    }

    public function portalRequest(string $path, array $parameters = []): array
    {
        abort_unless($path === '/billing_portal/sessions' || ($parameters === [] && ($path === '/account' || preg_match('~^/customers/cus_[A-Za-z0-9]+$~D', $path))), 503);

        return $this->send($path, $parameters, null, true);
    }

    private function send(string $path, array $parameters, ?string $key, bool $portal): array
    {
        $secret = config('billing.stripe.test.secret_key');
        abort_unless(config($portal ? 'billing.portal_enabled' : 'billing.checkout_enabled') === true
            && app()->environment('local', 'testing')
            && config('billing.stripe.mode') === 'test'
            && is_string($secret) && preg_match('/^sk_test_[a-zA-Z0-9]+$/D', $secret), 503);

        $client = Http::baseUrl('https://api.stripe.com/v1')
            ->acceptJson()->asForm()->withToken($secret)
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            ->withoutRedirecting()->connectTimeout(3)->timeout(8);

        try {
            if ($portal && $path === '/billing_portal/sessions') {
                $response = $client->post($path, $parameters);
            } else {
                $response = $key === null
                    ? $client->get($path)
                    : $client->withHeaders(['Idempotency-Key' => $key])->post($path, $parameters);
            }
        } catch (ConnectionException) {
            abort(503, 'Sandbox billing provider unavailable.');
        }

        abort_unless($response->successful() && is_array($response->json()), 503, 'Sandbox billing provider unavailable.');

        return $response->json();
    }
}
