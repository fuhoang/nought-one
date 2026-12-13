<?php

return [
    // Draft policy only. This switch enables planning, never delivery.
    'planning_enabled' => false,
    'lead_days' => [
        'transition_30_days' => 30,
        'transition_7_days' => 7,
        'transition_1_day' => 1,
    ],
    'candidate_window_minutes' => 60,
];
