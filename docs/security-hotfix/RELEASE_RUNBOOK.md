# Release runbook: ticket security hotfix

**Not approved, not deployed.** Each step needs the owner's explicit go-ahead. The release unit is this branch
(`security/ticket-access-qr-scanner-hotfix`) on top of `main`. It contains no mobile, account-deletion or
store-compliance code.

## 1. What ships

| Kind | Items |
|---|---|
| New code | `TicketAccessController`, `Services/Tickets/{TicketAccess,TicketPdfRenderer,TicketCheckIn}`, `Models/TicketDownloadGrant`, `Mail/TicketAccessLinksMail`, `Support/{QrImage,TicketLinks}`, `Console/Commands/RevokeTicketLinks`, `config/tickets.php` |
| Changed code | `Admin\TicketController` (scanner uses TicketCheckIn, local QR), `Admin\GuestListController` (local QR), `FrontTicketController` (number downloads removed, no-store), `CheckoutController` (confirmation uses grants), `UltramsgWhatsappService` (grants, log redaction), `TicketIssuanceService` (S1 switch), `IssuedTicket` (local QR, payload), `HolderTicketsIssuedMail`, `OrderTicketsIssuedMail` (local QR) |
| Views | `front/tickets/access` (new), `emails/tickets/access-links` (new), `front/layout/app` (`no_tracking`), `front/checkout/confirmation` (`rel=noreferrer`), `admin/tickets/{scanner,show,edit,partials/scanner-result}` |
| Routes | `/t/{n}` and `/tickets/public/{n}/download` now open the recovery page. New: `GET /tickets/download/{token}`, `GET\|POST /tickets/access`, `POST /tickets/access/{n}` |
| Static asset | `public/vendor/html5-qrcode/html5-qrcode-2.3.9.min.js` (+ LICENSE, README) |
| Dependency | `chillerlan/php-qrcode` 5.0.5 (+ `chillerlan/php-settings-container` 3.3.0). Needs the PHP **GD** extension |
| Migration | `2026_12_31_000001_create_ticket_download_grants_table` (new table; skips itself if the table exists; nothing else touched) |
| Tests | `TicketAccessSecurityTest`, `TicketSecuritySwitchesTest`, `ScannerAdmissionTest`, `Mysql/ScannerConcurrencyMysqlTest`, adjusted `CustomerPortalTest`, `RefundEndToEndJourneyTest`, `RefundTicketIntegrationTest` |

The full file list is in `TEST_RESULTS.md` §5.

## 2. Settings

| Variable | Default | At release |
|---|---|---|
| `TICKET_GRANT_DOWNLOADS_ENABLED` | `true` | leave unset (true) |
| `TICKET_ACCESS_MAIL_DELIVERY` | `after_response` | leave unset, unless a queue worker is known to run (`queue`) |
| `TICKET_SECURE_QR_PAYLOAD` | `false` | **leave false** (see §6) |
| `TICKET_SCANNER_STRICT` | `false` | **leave false** |

There is no switch for local QR rendering or for the old number links: those fixes are always on.

## 3. Before deploying (all read-only)

1. Approval checklist signed (`APPROVAL_CHECKLIST.md`).
2. Pick a quiet window: **not during an event's door time**. The scanner page changes (library source, canceled-ticket rule).
3. On the server:
   - `php -m | grep -i gd` shows `gd`;
   - `php -v` is ≥ 8.2;
   - there is free disk for `vendor/`.
4. Database backup taken and restorable (the migration only adds a table; the backup covers the unexpected).
5. Mail sends from production today: an order e-mail was delivered recently.
6. Note the current commit on the server (for rollback): `git rev-parse HEAD`.
7. Staging run passed (`TEST_RESULTS.md` §4). **Not done yet: no staging host exists.**

## 4. Deploy

```bash
php artisan down --render="errors::503"          # optional, a few seconds
git fetch origin && git checkout <approved commit of this branch, or main after the approved merge>
composer install --no-dev --optimize-autoloader --no-interaction
php artisan migrate --force                      # creates ticket_download_grants only
php artisan config:cache && php artisan route:cache && php artisan view:clear
php artisan up
```

- No queue worker is needed.
- No scheduler entry is needed. `tickets:revoke-links {n} --prune` can be run by hand.
- Clear any CDN or page cache for `/t/*` and `/tickets/public/*` if one is in front of the site.

## 5. Smoke tests right after deploy (use a staff-owned or synthetic ticket, never a customer's)

| # | Check | Expected |
|---|---|---|
| 1 | `curl -sI https://tkthouse.com/t/<a test ticket number>` | `200`, `text/html`, `Cache-Control: … no-store`, `Referrer-Policy: no-referrer`; **not** `application/pdf` |
| 2 | Open that page, press "E-mail me this ticket" | "If we found tickets…" page; the test inbox receives one mail within minutes |
| 3 | Open the mailed link | PDF downloads; the QR scans to the same ticket number as before |
| 4 | `curl -sI https://tkthouse.com/tickets/download/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA` | `410`, HTML |
| 5 | Sign in as the test owner → My tickets → download | PDF, `no-store` |
| 6 | View source of a ticket page or the PDF | no `api.qrserver.com` |
| 7 | Scanner on the door phone: `/scanner` → log in → page loads, camera starts | library loads from `/vendor/html5-qrcode/…` (DevTools → Network), no unpkg |
| 8 | Scan the test ticket → Check In | admitted; rescan → "ALREADY CHECKED IN" |
| 9 | Cancel a second test ticket in the dashboard → scan it | "CANCELED … Entry is not allowed", no Check In button |
| 10 | Guest test checkout (fake/cheap ticket only if approved) → confirmation page download | PDF via `/tickets/download/…` |
| 11 | WhatsApp (only if enabled and only to a staff number) | document arrives, or a text with a `/tickets/download/…` link |

## 6. Later, separately approved: secure QR for new tickets (S1)

1. On staging, set `TICKET_SECURE_QR_PAYLOAD=true` and issue a test ticket. Check its QR is `TKH-…`.
2. Scan it with **every** device and browser used at the door (website scanner today; the app scanner once it ships).
   It must be admitted. Also check the number typed by hand.
3. Set it in production outside door hours.
4. Optional, later: `TICKET_SCANNER_STRICT=true`. Only tickets with a `TKH-` payload are affected, and their number no
   longer admits.

## 7. Monitoring (first 72 hours)

- `scan_logs.action`:
  - spikes of `lookup_failed`;
  - any `status_update_rejected_canceled` (these are the tickets that would have been admitted before; check each one
    with the door team);
  - `status_update_rejected_duplicate`.
- Web server log:
  - 410s on `/tickets/download/*` (old or used links);
  - 429s on `/tickets/access*` (abuse or a confused customer);
  - volume of `/t/*`.
- Mail log: delivery of "Your ticket download link" mails.
- Support inbox: customers who cannot get their ticket (use `SUPPORT_SCRIPT.md`).
- `SELECT purpose, COUNT(*) FROM ticket_download_grants GROUP BY purpose;` grows with checkouts, WhatsApp and recovery.

## 8. Customer-facing changes

- Old ticket links (WhatsApp messages, screenshots, bookmarks) no longer download a PDF. They offer to e-mail a fresh
  link to the booking's address. The ticket itself stays valid.
- New download links expire (24 h on the confirmation page, 72 h by e-mail, 2 days after the event for WhatsApp).
- Staff-canceled tickets are refused at the door. Before, they were admitted.
