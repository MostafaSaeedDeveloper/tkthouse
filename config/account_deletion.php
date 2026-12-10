<?php

/*
| Account deletion (docs/mobile/14-account-deletion.md).
| POLICY VALUES THAT NEED THE OWNER'S APPROVAL before production are marked "POLICY".
*/
return [
    // POLICY: the internal handling period. Open requests older than this are shown as overdue and staff are reminded
    // (at most once a day). It is NOT shown to customers as a promise until the owner approves a public timeframe.
    'handling_days' => (int) env('ACCOUNT_DELETION_HANDLING_DAYS', 30),

    // POLICY: a timeframe the public page and e-mails may promise ("within N days"). null = no promise is made.
    'public_timeframe_days' => env('ACCOUNT_DELETION_PUBLIC_DAYS') !== null ? (int) env('ACCOUNT_DELETION_PUBLIC_DAYS') : null,

    // Queue for customer e-mails about deletion requests (retried; never sent before the processing transaction commits).
    'mail_queue' => env('ACCOUNT_DELETION_MAIL_QUEUE', 'default'),
];
