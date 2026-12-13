<?php

return [
    // Both entry points also require the testing application environment.
    'fixture_intake_enabled' => env('BILLING_FIXTURE_INTAKE_ENABLED', false),
    'fixture_secret' => env('BILLING_FIXTURE_SECRET'),
    'fixture_account' => env('BILLING_FIXTURE_ACCOUNT'),
];
