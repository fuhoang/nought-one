<?php

use App\Support\CardAppearance;
use App\Support\PlanId;

return [
    // Future enforcement consumers must check this separately from configured limits.
    'enforcement_enabled' => env('ENTITLEMENT_ENFORCEMENT_ENABLED', false),

    'implemented_features' => [
        'public_profiles',
        'custom_slugs',
        'profile_photos',
        'company_logos',
        'contact_information',
        'social_and_website_links',
        'link_visibility',
        'unlimited_views_and_sharing',
        'standard_qr',
        'contact_downloads',
        'standard_appearance',
        'standard_analytics',
    ],

    'plans' => [
        PlanId::Free->value => [
            'creation_limit' => 2,
            'non_archived_limit' => 2,
            'templates' => CardAppearance::TEMPLATES,
            'analytics_days' => [7, 30],
            'planned_features' => [],
        ],
        PlanId::Pro->value => [
            'creation_limit' => 10,
            'non_archived_limit' => 10,
            'templates' => [...CardAppearance::TEMPLATES, 'editorial', 'signature'],
            'analytics_days' => [7, 30, 90],
            'planned_features' => [
                'remove_promotional_branding',
                'premium_templates',
                'custom_accent',
                'custom_qr_colors',
                'company_logo_in_qr',
                'extended_analytics',
                'individual_link_performance',
            ],
        ],
    ],
];
