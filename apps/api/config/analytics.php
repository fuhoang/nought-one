<?php

return [
    'rate_limits' => [
        'per_ip' => max(1, (int) env('ANALYTICS_EVENTS_PER_IP_PER_MINUTE', 60)),
        'per_card_ip' => max(1, (int) env('ANALYTICS_EVENTS_PER_CARD_IP_PER_MINUTE', 20)),
    ],
];
