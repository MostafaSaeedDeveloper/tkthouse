<?php

/*
| Ticket security switches (findings S1–S3 in docs/mobile/12-security-findings.md).
| Every default keeps TODAY's behaviour: existing tickets, QR codes, scanner and links are unchanged until a switch is
| turned on deliberately, after approval and the rollout steps in that document.
*/
return [
    // S3 — where QR images are drawn. "external" = api.qrserver.com (today); "local" = on this server, same payload.
    'qr_renderer' => env('TICKET_QR_RENDERER', 'external'),

    // S1 — NEW tickets get an unguessable QR payload ("TKH-" + 26 random letters). Old tickets keep theirs.
    'secure_qr_payload' => (bool) env('TICKET_SECURE_QR_PAYLOAD', false),

    // S1 — the scanner refuses a ticket that HAS a secure payload when it is presented by its (guessable) number.
    // Tickets without a secure payload (everything issued before the switch) scan exactly as before.
    'scanner_require_secure_payload' => (bool) env('TICKET_SCANNER_STRICT', false),

    // S2 — /t/{number} download links: "legacy" (today, any number works), "verify" (needs the ?k= tag that new
    // links carry), "disabled" (404; customers use their account or e-mail).
    'short_link_mode' => env('TICKET_SHORT_LINK_MODE', 'legacy'),
];
