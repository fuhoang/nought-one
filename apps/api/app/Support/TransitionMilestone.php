<?php

namespace App\Support;

enum TransitionMilestone: string
{
    case ThirtyDays = 'transition_30_days';
    case SevenDays = 'transition_7_days';
    case OneDay = 'transition_1_day';
    case Applied = 'transition_applied';
}
