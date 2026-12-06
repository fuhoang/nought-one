<?php

return [
    'apple' => [
        'enabled' => env('WALLET_APPLE_ENABLED', false),
        'pass_type_identifier' => env('WALLET_APPLE_PASS_TYPE_ID'),
        'team_identifier' => env('WALLET_APPLE_TEAM_ID'),
        'organization_name' => env('WALLET_APPLE_ORGANIZATION_NAME', 'nought.one'),
    ],
];
