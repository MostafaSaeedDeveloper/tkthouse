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
];
