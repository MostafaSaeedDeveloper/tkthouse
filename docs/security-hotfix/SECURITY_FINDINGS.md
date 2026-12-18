# Ticket security hotfix: findings and fixes

Scope: the existing website (tkthouse.com), its ticket links, QR codes and staff scanner. Base: `main` at
`1eb09c8b66030dacec88a09051d772ecbd6d9ab0`. Nothing here is deployed. Every statement about `main` below was checked
in that commit's code.

## How tickets work on `main` (audit)

| Area | Behaviour on `main` | Where |
|---|---|---|
| Ticket number | `sprintf('%06d%03d%02d', order_id, item_id, seat)`: 11 digits built from sequential ids, so numbers can be **enumerated** | `TicketIssuanceService::ticketNumber()` |
| Guest-list number | `random_int(1000000000, 9999999999)` (10 digits) | `Admin\GuestListController` |
| QR payload | `tickets.qr_payload` = the ticket number | `TicketIssuanceService::issue()` |
| QR image | Built by `https://api.qrserver.com/...?data=<payload>`: the payload is sent to a third party | `IssuedTicket::qrUrl()`, `FrontTicketController`, admin `TicketController`/`GuestListController`, ticket mails, WhatsApp |
| `/t/{ticketNumber}` | Redirects to a **freshly signed** 7-day URL for `/tickets/public/{n}/download`, which returns the PDF (with the QR) | `FrontTicketController::shortDownload()` / `publicDownloadByNumber()` |
| WhatsApp | Sends `/t/{n}` links and signed download URLs | `UltramsgWhatsappService` |
| Guest checkout confirmation | Signed 1-hour download URLs by ticket number | `CheckoutController::confirmation()` |
| Signed-in customer | `/tickets/{uuid}` (+ download, wallet): owner-only | `FrontTicketController::authorizeTicket()` |
| Scanner login | `/scanner` (username + password, active users with `scanner.access` / scanner role) | `Admin\TicketController::scannerLogin*` |
| Scanner lookup | Finds by number (any 8+ digit run in the scanned text), by `qr_payload` or by raw value; limited to the scanner's managed events | `Admin\TicketController::findScannedTicket()` |
| Check-in | `POST dashboard/scanner/{ticket}/status`, statuses `not_checked_in`/`checked_in`/`canceled`, row-locked duplicate check; refunded tickets refused | `Admin\TicketController::scannerStatus()` |
| Statuses | `not_checked_in`, `checked_in`, `canceled`; refund cancellation = `canceled` + `cancellation_source=refund` (or `canceled_by_refund_id`) | `Ticket::isRefundCanceled()` |
| Order cancellation | Does **not** cancel tickets by itself; only refund processing and staff edits change ticket status | (no code path found that maps order status to ticket status) |
| Event dates | The scanner has **no** date rule; tickets for past events still scan | — |
| Scanner JS | `<script src="https://unpkg.com/html5-qrcode">`: unpinned "latest", no integrity | `admin/tickets/scanner.blade.php` |
| Feature flags | None for tickets | — |

## Findings

| ID | Severity | Finding | Who is affected | Status in this hotfix |
|---|---|---|---|---|
| **S2** | **Critical** | Anyone who knows or guesses a ticket number opens `/t/{number}` and receives that customer's PDF ticket with its admitting QR code. Numbers can be enumerated (order id + item id + seat) and they appear in WhatsApp texts and screenshots. Staff-canceled tickets can be downloaded too. | Every customer | **Fixed** (always on once deployed) |
| **S1** | **Critical** (door) | The QR payload is the ticket number, so anyone can **make** an admitting QR for a valid ticket without downloading anything. | Admission control | **Mitigated for new tickets** behind two switches, both **off**. Existing tickets keep their QR (by design: no change to issued tickets). |
| **S3** | High | Every QR payload, the value that admits a person, is sent to `api.qrserver.com`, which can log it. Rendering also fails when that service is down. | Every ticket | **Fixed** (no switch; local rendering) |
| **S6** | **Critical** (door) | A ticket canceled by staff (not by a refund) is shown as "Ticket Found" with a **Check In** button, and the server admits it. A scanner user can also POST `not_checked_in` to reactivate a canceled ticket. | Admission control | **Fixed** |
| **S3b** | High | The scanner page loads `html5-qrcode` from unpkg **unpinned**. unpkg started serving a new release, **2.3.9 (published 2026-12-06)**, to the live scanner automatically. | Scanner staff, every admission | **Fixed**: 2.3.9 vendored, served from the site with SRI. The 2.3.8→2.3.9 source diff was reviewed: defensive DOM checks only; no network, storage or script-loading code. |
| S7 | Medium | Recovery and download pages carried Google Analytics and the Meta Pixel, which receive the page URL. | Customers | **Fixed**: those pages set `no_tracking` |
| S8 | Info | Scan logs (`scan_logs.payload`) store the scanned value. With secure payloads this is a credential in the audit table. | Admin DB | Unchanged (existing behaviour); see risks |

## What changed

### S2: ticket download grants and recovery
- `GET /tickets/download/{token}` is the **only** PDF download without sign-in. The token is 32 random bytes
  (base64url, 43 characters). Only its SHA-256 is stored, in `ticket_download_grants`. Each grant is bound to one
  ticket and one purpose, has an expiry and a use limit, and can be revoked. It is redeemed under a row lock.

  | Purpose | Lifetime | Uses |
  |---|---|---|
  | `whatsapp` (link in the WhatsApp text) | until 2 days after the event day (1–90 days; 30 if no date) | 50 |
  | `whatsapp_fetch` (UltraMsg fetches the PDF to attach it) | 120 min | 3 |
  | `checkout` (guest confirmation page) | 24 h, reused, re-minted when < 1 h left | 20 |
  | `recovery` (e-mailed link) | 72 h | 20 |

  A grant stops working when the ticket is canceled, refunded or deleted. Responses: `Cache-Control: no-store,
  private`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`. No analytics or ad tags. Tokens are removed from
  logged WhatsApp errors. `tickets:revoke-links {ticket_number}` revokes all grants of a ticket (`--prune` deletes
  expired ones).
- **Old links** (`/t/{n}`, `/tickets/public/{n}/download`, signed or not) open a page instead of a PDF. "E-mail me this
  ticket" sends fresh `recovery` links **only to the addresses already on file** for that ticket (holder and buyer).
  The other way in is `GET /tickets/access`: a visitor enters an e-mail and the links go **to that address only**, for
  tickets whose holder or buyer e-mail it is.
  - **Verification** is possession of the inbox: the links only ever go to an address that is already on the booking,
    so no OTP is needed (there is nothing to replay).
  - **Enumeration:** every request gets the same page. No mail is sent inside the request (it goes out after the response), so known and unknown addresses take about the same time.
  - **Brute force and mail flooding:** `throttle:5,10` per IP; at most 3 sends per ticket per day and per e-mail per
    hour; at most 30 tickets per mail.
  - No account is needed. Previously issued tickets stay valid; only the **way to download** changes.
- Signed-in owners (`/tickets/{uuid}`) and admins keep their access, now with no-store headers.
- Guest checkout confirmation and WhatsApp now use grants instead of signed number URLs.
- **Emergency switch** `TICKET_GRANT_DOWNLOADS_ENABLED=false` pauses anonymous grant downloads ("temporarily
  unavailable", 503). Owners and admins keep access. It never re-opens number-based downloads.

### S3: local QR rendering
`App\Support\QrImage` (chillerlan/php-qrcode 5.0.5, GD, PNG data URI) draws every QR: PDFs, customer pages, e-mails,
admin ticket pages, guest list and WhatsApp PDFs. The **encoded value is unchanged**: a test decodes the generated
image back to the exact payload. There is deliberately **no switch** back to a third-party renderer.

### S1: secure payloads (off)
- `TICKET_SECURE_QR_PAYLOAD=true`: **new** tickets get `TKH-` followed by 26 random A–Z letters (`random_int`, about
  122 bits). The payload is checked for uniqueness, including against deleted tickets, with 5 attempts. It contains no
  digits, so the scanner's "8+ digits = ticket number" rule can never misread it. The ticket number stays the human
  reference.
- `TICKET_SCANNER_STRICT=true`: a ticket that **has** a secure payload must be presented by that payload, so a code
  made from its number is refused. Tickets without one (all issued before) scan exactly as today.
- Existing payloads are never changed or migrated.

### S6: scanner admission engine
`App\Services\Tickets\TicketCheckIn` is now the single check-in engine. The website scanner uses it, and the mobile
staff scanner (PR #176) must use the same class. Under a row lock it re-reads the ticket and:
- refuses refunded tickets (`status_update_rejected_refunded`);
- refuses staff-canceled tickets for **every** scanner status change, so the scanner can neither admit nor reactivate
  them (`status_update_rejected_canceled`). Reactivation stays an admin edit (`tickets.update`);
- refuses a second check-in (`status_update_rejected_duplicate`);
- with an event given, refuses a ticket of another event (`status_update_rejected_wrong_event`);
- otherwise records the change (`status_update`), with the same `scan_logs` columns as before.

Lookup of a staff-canceled ticket now answers `409 {"code":"canceled"}` with "Entry Denied" and no Check In button.
Unchanged:
- the meaning of statuses;
- the refund rule;
- the managed-event scoping (tickets of other events are "not found");
- duplicate handling;
- no date rule is added.
