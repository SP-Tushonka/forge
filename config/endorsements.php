<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Endorsements Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for mod and addon endorsements. The rate limit guards the toggle
    | button, which is a single click and therefore trivially spammable. Staff
    | are exempt from it. The minimum account age is a cheap throttle on
    | throwaway accounts being spun up to inflate a mod's or addon's standing.
    |
    */

    'min_account_age_days' => (int) env('ENDORSEMENTS_MIN_ACCOUNT_AGE_DAYS', 7),

    'rate_limiting' => [
        'max_attempts' => (int) env('ENDORSEMENTS_MAX_ATTEMPTS', 20),
        'duration_seconds' => (int) env('ENDORSEMENTS_RATE_DURATION', 60),
    ],
];
