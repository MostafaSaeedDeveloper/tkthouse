<?php

/*
| Customer push notifications (mobile app) through Firebase Cloud Messaging HTTP v1.
| OFF unless PUSH_ENABLED=true AND an FCM service account is configured. Nothing is ever sent from local, test or CI runs
| unless a test fakes the client. On staging set PUSH_ALLOWED_EMAILS to the synthetic QA accounts only.
| Payloads carry no payment data, no QR/ticket secrets and no personal details beyond the customer's own order number.
*/

return [
    'enabled' => (bool) env('PUSH_ENABLED', false),

    // "*" = every customer (production, after approval); a comma list = only these e-mails; "none" = nobody.
    'allowed_emails' => env('PUSH_ALLOWED_EMAILS', 'none'),

    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        // Service-account JSON, base64-encoded (secret; set on the server only, never in the app).
        'credentials_base64' => env('FCM_CREDENTIALS_BASE64'),
        'timeout' => 10,
    ],

    // Queue used for push jobs (separate from mail so a slow provider never delays tickets e-mails).
    'queue' => env('PUSH_QUEUE', 'push'),

    // Event reminders: how long before the start (hours).
    'reminder_hours_before' => (int) env('PUSH_REMINDER_HOURS', 24),
];
