<?php

return [
    // Whether a ticket that was checked OUT may be checked in again. Ticket validity rules (canceled / refunded) always apply on top.
    'allow_reentry' => filter_var(env('SCANNER_ALLOW_REENTRY', true), FILTER_VALIDATE_BOOLEAN),
];
