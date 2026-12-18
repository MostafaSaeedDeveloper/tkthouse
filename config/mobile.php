<?php

/*
| Mobile API settings. No secrets live here: payment gateway keys stay in config/payments.php and are never sent to the app.
*/

return [
    // Lifetime of a customer app token. The app signs in again after this.
    'token_ttl_days' => (int) env('MOBILE_TOKEN_TTL_DAYS', 90),

    // Default / maximum page sizes for list endpoints.
    'per_page' => 12,
    'max_per_page' => 50,

    // Pending mobile registrations (before the e-mail code is entered).
    'register_otp_ttl_minutes' => 10,
    'register_otp_max_attempts' => 5,

    /*
    | Mobile booking & checkout (Phase 2). OFF unless explicitly enabled: while off, every /api/v1/checkout/* endpoint and the
    | payment hand-off page answer 503 "checkout_disabled" and the app sends customers to the website instead. Turning it on is a
    | release decision (see docs/mobile/09-security-production-readiness.md), never a side effect of deploying this code.
    */
    'checkout' => [
        'enabled' => (bool) env('MOBILE_CHECKOUT_ENABLED', false),
        // Lifetime of the single-use link that opens the hosted payment page in the in-app browser.
        'handoff_ttl_minutes' => 10,
        // How long an Idempotency-Key keeps answering with the order it created.
        'idempotency_ttl_hours' => 48,
    ],

    /*
    | Staff scanner in the app (/api/v1/staff/*). OFF unless explicitly enabled. It depends on the scanner engine from the
    | separately approved security hotfix (App\Services\Tickets\TicketCheckIn): enable it only after that hotfix is
    | deployed. The website scanner is never affected.
    */
    'staff_scanner' => [
        'enabled' => (bool) env('MOBILE_STAFF_SCANNER_ENABLED', false),
        // A staff token lasts one shift; the app asks staff to sign in again after this.
        'token_ttl_hours' => (int) env('MOBILE_STAFF_TOKEN_TTL_HOURS', 12),
    ],
];
