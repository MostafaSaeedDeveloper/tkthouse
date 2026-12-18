<?php

return [
    /*
    | A unit is held from the moment an accommodation order is PLACED (never while browsing). The hold lasts until the order's
    | payment deadline (Settings → pending payment timeout) plus this grace, so a payment completed at the very end of the
    | window still finds its unit. A later payment re-checks stock under lock (see StayInventory::confirmForPaidOrder).
    */
    'hold_grace_minutes' => (int) env('STAY_HOLD_GRACE_MINUTES', 15),

    /* Orders that need admin approval before payment keep their units this long while waiting for the decision. */
    'approval_hold_hours' => (int) env('STAY_APPROVAL_HOLD_HOURS', 48),

    /* Fixed timezone for new accommodation listings (the event can override it). */
    'default_timezone' => env('STAY_DEFAULT_TIMEZONE', 'Africa/Cairo'),

    /* After Hours setup: the verified public slug of the source event and the setup key of the linked listing. */
    'after_hours' => [
        'source_slug' => env('STAY_AFTER_HOURS_SOURCE_SLUG', 'after-hours'),
        'expected_name' => 'After Hours',
        'expected_venue' => 'Forgotten Island',
        'expected_start' => '2026-12-31',
        'expected_end' => '2027-01-02',
        'setup_key' => 'after-hours-2026:accommodation',
        'listing_name' => 'Forgotten Island',
        'listing_slug' => 'forgotten-island-accommodation',
    ],
];
