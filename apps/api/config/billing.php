<?php

return [
    // Both entry points also require the testing application environment.
    'fixture_intake_enabled' => env('BILLING_FIXTURE_INTAKE_ENABLED', false),
    'fixture_secret' => env('BILLING_FIXTURE_SECRET'),
    'fixture_account' => env('BILLING_FIXTURE_ACCOUNT'),

    // Configuration validation only. There is no payment execution path in this slice.
    'stripe' => [
        'enabled' => false,
        'mode' => env('BILLING_STRIPE_MODE'),
        'test' => [
            'account_id' => env('BILLING_STRIPE_TEST_ACCOUNT_ID'),
            'secret_key' => env('BILLING_STRIPE_TEST_SECRET_KEY'),
            'webhook_secret' => env('BILLING_STRIPE_TEST_WEBHOOK_SECRET'),
            'currency' => null,
            'approved_pro_prices' => [],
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
