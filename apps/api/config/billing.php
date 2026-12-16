<?php

return [
    // Both entry points also require the testing application environment.
    'fixture_intake_enabled' => env('BILLING_FIXTURE_INTAKE_ENABLED', false),
    'fixture_secret' => env('BILLING_FIXTURE_SECRET'),
    'fixture_account' => env('BILLING_FIXTURE_ACCOUNT'),

    'test_webhooks_enabled' => env('BILLING_STRIPE_TEST_WEBHOOKS_ENABLED', false),

    'checkout_enabled' => env('BILLING_STRIPE_TEST_CHECKOUT_ENABLED', false),
    'portal_enabled' => env('BILLING_STRIPE_TEST_PORTAL_ENABLED', false),
    'portal_configuration' => env('BILLING_STRIPE_TEST_PORTAL_CONFIGURATION_ID'),

    'stripe' => [
        'enabled' => in_array(env('APP_ENV'), ['local', 'testing'], true)
            && env('BILLING_STRIPE_TEST_CHECKOUT_ENABLED', false) === true
            && env('BILLING_STRIPE_MODE') === 'test',
        'mode' => env('BILLING_STRIPE_MODE'),
        'test' => [
            'account_id' => env('BILLING_STRIPE_TEST_ACCOUNT_ID'),
            'secret_key' => env('BILLING_STRIPE_TEST_SECRET_KEY'),
            'webhook_secret' => env('BILLING_STRIPE_TEST_WEBHOOK_SECRET'),
            'currency' => env('BILLING_STRIPE_TEST_CURRENCY'),
            'approved_pro_prices' => [
                'month' => [
                    'price_id' => env('BILLING_STRIPE_TEST_MONTH_PRICE'),
                    'amount_minor' => filter_var(env('BILLING_STRIPE_TEST_MONTH_AMOUNT'), FILTER_VALIDATE_INT),
                ],
                'year' => [
                    'price_id' => env('BILLING_STRIPE_TEST_YEAR_PRICE'),
                    'amount_minor' => filter_var(env('BILLING_STRIPE_TEST_YEAR_AMOUNT'), FILTER_VALIDATE_INT),
                ],
            ],
        ],
        'live' => [
            'account_id' => env('BILLING_STRIPE_LIVE_ACCOUNT_ID'),
            'secret_key' => env('BILLING_STRIPE_LIVE_SECRET_KEY'),
            'webhook_secret' => env('BILLING_STRIPE_LIVE_WEBHOOK_SECRET'),
            'currency' => null,
            'approved_pro_prices' => [],
        ],
    ],
];
