<?php

/*
| Ticket security switches (findings S1–S3 in docs/mobile/12-security-findings.md).
| The S1 defaults keep TODAY's behaviour: existing tickets, QR codes, scanner and links are unchanged until a switch is
| turned on deliberately, after approval and the rollout steps in that document.
*/
return [
    // S3 — QR images are always drawn on this server (App\Support\QrImage); the former TICKET_QR_RENDERER switch and the
    // external renderer were removed. S2 — ticket downloads without sign-in use App\Services\Tickets\TicketAccess
    // grants; the former TICKET_SHORT_LINK_MODE switch was removed with the number-only links it protected.

    // S1 — NEW tickets get an unguessable QR payload ("TKH-" + 26 random letters). Old tickets keep theirs.
    'secure_qr_payload' => (bool) env('TICKET_SECURE_QR_PAYLOAD', false),

    // S1 — the scanner refuses a ticket that HAS a secure payload when it is presented by its (guessable) number.
    // Tickets without a secure payload (everything issued before the switch) scan exactly as before.
    'scanner_require_secure_payload' => (bool) env('TICKET_SCANNER_STRICT', false),

    // S2 emergency switch. false = anonymous grant downloads show "temporarily unavailable"; owners (signed in) and
    // admins keep access. Turning it off never re-opens number-based downloads. Default: on.
    'grant_downloads_enabled' => (bool) env('TICKET_GRANT_DOWNLOADS_ENABLED', true),

    // How recovery e-mails are sent: "after_response" (default; no queue worker needed) or "queue".
    'access_mail_delivery' => env('TICKET_ACCESS_MAIL_DELIVERY', 'after_response'),
];
