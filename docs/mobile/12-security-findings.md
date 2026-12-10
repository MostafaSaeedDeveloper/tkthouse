# 12 · Security findings, switches and server setup (push, account)

**Nothing here is deployed.** S2 and S3 are now code fixes, not switches: they take effect only when this branch is deployed to the website, which needs explicit approval (section 1.4). The S1 switches still default to today's behaviour and are **not** enabled anywhere.

## 1. Findings on the LIVE website (pre-existing, not caused by the app)

| ID | Severity | Finding | Status in this branch |
|---|---|---|---|
| **S2** | **Critical** | `GET /t/{ticketNumber}` (and the 7-day signed `/tickets/public/{n}/download` URLs it mints) need **no authentication**. Ticket numbers are predictable (`order id · item id · seat`), so anyone can enumerate numbers and download other customers' tickets: holder name and a working QR code. Affects the live site today, app or not. | **Fixed in code (not deployed).** Number-based links no longer return a PDF. Unauthenticated downloads use random, hashed, expiring, use-limited, revocable grants (§1.1). |
| **S1** | Critical | The QR payload is the ticket number, so it is guessable. A forged QR for a neighbouring ticket scans as valid if that ticket has not been used yet. | Fix built, **switches off**: `TICKET_SECURE_QR_PAYLOAD`, `TICKET_SCANNER_STRICT` (§1.2). Uniqueness check added. Old tickets keep scanning. |
| **S3** | High | QR images were drawn by the third party `api.qrserver.com`: every payload (= admission credential) was sent to it, and PDFs/e-mails broke when it was down. | **Fixed in code (not deployed).** Every QR (web, PDFs, e-mails, admin, mobile API) is drawn on the server by `App\Support\QrImage` (`chillerlan/php-qrcode`). The external renderer and its switch were removed. Same payload, so scanners read the same value (proven by decoding the image in a test). The app already draws on the device (`qr_flutter`). |
| S3b | Medium (new) | The admin scanner page loads `https://unpkg.com/html5-qrcode` **unpinned** and without SRI, with a staff session open. Decoding is local, so payloads are not sent, but a compromised CDN package would run on the scanner page. | **Not changed** (touches the live scanner). Recommendation: vendor a pinned copy into `public/vendor/` or pin a version with `integrity=`. Needs approval and a test on the real scanner device. |
| S6 | Low (new) | The scanner lets staff set `checked_in` on a ticket that was canceled by staff (not by a refund). Refund-canceled tickets are always refused. | **Not changed** (scanner behaviour). The result card shows the canceled status. Decide whether staff override should stay. |
| S4 | Medium | CORS allows `*` on `api/*`. This is acceptable with bearer tokens and no cookies. | Review `config/cors.php` before any web client is added. |
| S5 | Info | 60 pre-existing test failures on `main` (date-dependent). | Unchanged; see section 5. |

Evidence: `tests/Feature/TicketAccessSecurityTest.php` (19 tests, one section per finding), `tests/Feature/TicketSecuritySwitchesTest.php` (2), and the updated `RefundEndToEndJourneyTest` and `CustomerPortalTest`.

### 1.1 S2: how tickets are reached now

| Who | Route | Control |
|---|---|---|
| Signed-in owner (or verified gift holder) | `/tickets/{uuid}`, `/download`, `/wallet` | Ownership check (unchanged); responses now `Cache-Control: no-store, private`, `Referrer-Policy: no-referrer` |
| App user | `/api/v1/me/tickets/{uuid}/pdf` | Bearer token, owner-scoped, `no-store` (unchanged) |
| Admin / staff | `/dashboard/tickets/{id}/download` | `tickets.view` permission (unchanged) |
| Guest who just paid (same browser) | Confirmation page → `/tickets/download/{grant}` | Grant purpose `checkout`: 24 h, 20 uses, kept in that browser session |
| WhatsApp (UltraMsg fetches the PDF) | `/tickets/download/{grant}` | Purpose `whatsapp_fetch`: 2 h, 3 uses. Fallback: the PDF is rendered in-process and sent inline |
| WhatsApp text fallback | `/tickets/download/{grant}` | Purpose `whatsapp`: until 2 days after the event (1–90 days), 50 uses |
| Anyone with an old link, or who lost theirs | `/t/{n}`, `/tickets/public/{n}/download`, `/tickets/access` | Recovery page. **No PDF.** "E-mail me this ticket" sends fresh grants **only** to the holder and buyer addresses already on file. "E-mail me my tickets" sends grants only to the address typed, and only for tickets whose holder or buyer e-mail is that address. Same answer whether or not anything matched. Silent limits: 3 sends per ticket per day, 3 per e-mail per hour, plus 5 requests per 10 minutes per IP. |

Grant properties (`App\Services\Tickets\TicketAccess`, table `ticket_download_grants`):
- 32 random bytes (`random_bytes`), base64url, 43 characters. Only the SHA-256 is stored, so a database leak does not leak working links.
- Bound to one ticket. Not derived from the ticket number.
- `expires_at`, `max_uses` (counted under a row lock), `revoked_at`.
- Refused if the ticket is canceled (refund or staff) or soft-deleted, whatever the grant says.
- Revocation: `php artisan tickets:revoke-links {ticket_number}` (add `--prune` to delete grants expired more than 30 days ago).
- Responses: `no-store`, `Pragma: no-cache`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex`. Links carry `rel="noreferrer"`. UltraMsg error messages are redacted before logging, so grants and inline PDFs never reach the log.
- Residual: the grant is in the URL path, so the web server's **access log** records it. Grants expire and are use-limited; restrict access-log retention, or exclude `/tickets/download/` from it, at deployment.

### 1.2 Legacy links: compatibility and transition

Links already issued by the live site:

| Link | Where it was sent | After deployment |
|---|---|---|
| `/t/{n}` | WhatsApp text fallback | Recovery page; one tap e-mails fresh links to the addresses on file |
| `/tickets/public/{n}/download?expires=…&signature=…` (7 days) | WhatsApp document URL | Same recovery page |
| Same, 1 hour | Guest confirmation page | Same recovery page; reloading the confirmation page in that browser shows new grant links |
| `/tickets/{uuid}` and `/download` | Ticket e-mails | Unchanged (sign-in) |
| PDFs attached to e-mails and WhatsApp | Customers' devices | Unchanged; their QR codes are unchanged |

No previously issued link is silently broken: every one lands on a page that explains why and gets the customer a new link in one step. No unauthorized access is kept: the number alone never produces a PDF, signed or not. There is no `legacy` mode to fall back to (the former `TICKET_SHORT_LINK_MODE` and `?k=` tag are removed).

### 1.3 S1: identifiers and the scanner

- New tickets with `TICKET_SECURE_QR_PAYLOAD=true`: `TKH-` + 26 random letters (`random_int`, ~122 bits), checked unique against all tickets including deleted ones, retried on collision. Letters only, so the scanner's "8+ digits = ticket number" parsing can never misread it.
- Ticket **numbers** keep their format: they are printed, used by staff and by integrations. They are no longer a credential for downloads (S2) and, in strict mode, not for admission either.
- Scanner (unchanged protocol): looks up by `ticket_number` or `qr_payload`, scoped to the scanner's events. Refund-canceled tickets are refused at lookup and check-in. Check-in is atomic (`lockForUpdate`), so a second scan is refused as `status_update_rejected_duplicate`. All tested.
- Residual: **tickets issued before the switch stay guessable for admission** until their events end, because their printed QR *is* the number. Re-issuing them would change QR codes customers already hold, so this needs a separate decision (`TICKET_SCANNER_STRICT` only protects tickets that have a secure payload).

### 1.4 Rollout (each step needs explicit approval; none has been done)

1. **Website release with S2 + S3** (code, no switch): additive migration `2026_12_31_000001_create_ticket_download_grants_table`; queue worker running (recovery e-mails are queued); `php artisan route:clear config:clear view:clear`. Verify on staging first: guest checkout download, WhatsApp to a test number, old `/t/{n}` link → recovery page → e-mail arrives at a test mailbox, admin PDF, scanner with the real device.
2. **S1 step 1:** `TICKET_SECURE_QR_PAYLOAD=true`. Test the real scanner device on staging with a new and an old ticket.
3. **S1 step 2:** after the events that have old tickets are over, `TICKET_SCANNER_STRICT=true`.

### 1.5 Rollback

| Control | Rollback | Allowed? |
|---|---|---|
| S2 grants and recovery page | Redeploy the previous release. The new table can stay; it is unused by old code. | **Never roll back to serving PDFs by ticket number.** If the release must be reverted for another reason, block `/t/` and `/tickets/public/` at the web server first. |
| S3 local QR | Redeploy previous release | **Never** re-enable the external renderer: it sends admission credentials to a third party. If GD fails, fix GD. |
| `TICKET_SECURE_QR_PAYLOAD` | Set `false`, `php artisan config:clear` | Yes. Tickets already issued with `TKH-` payloads keep scanning (lookup by `qr_payload` does not depend on the switch). |
| `TICKET_SCANNER_STRICT` | Set `false`, `config:clear` | Yes, but only as an emergency at the door; it re-opens number-based admission for secure tickets. |
| `ticket_download_grants` table | Do **not** drop while any release that uses it is live. | — |

## 2. Mobile-specific controls (implemented)

| Risk | Control | Evidence |
|---|---|---|
| Seeing another customer's orders or tickets | Every `/me/*` query is scoped to the token's user; another user's resource returns `404` | API tests; real-API journey test 8 (other customer → 404) |
| Token theft from the device | Sanctum token in Keychain / EncryptedSharedPreferences; 90-day expiry; logout revokes it; account deletion revokes all | `AuthApiTest`, real-API test 9 |
| Payment success faked by the client | The app has no endpoint that sets "paid". It only polls `payment-status`, which reads the server's gateway-verified state. Closing the browser never means paid. | `CheckoutApiTest`; real-API failed-payment test |
| Payment-link theft | `payment_link_token` never leaves the server; single-use, 10-minute signed hand-off | `CheckoutApiTest` |
| Secrets in the app | No gateway, FCM service-account or Appetize secrets in the app. Firebase *client* options are public identifiers, passed by `--dart-define`. | Code review; `config/*.json` hold URLs only |
| Push payload leaks | Payloads carry `type`, `order_number`/`ticket_id` and a route. No amounts, QR payloads, tokens, e-mail addresses or payment data. | `PushNotificationsTest` (payload assertions) |
| Push sent to real customers by accident | `PUSH_ENABLED=false` and `PUSH_ALLOWED_EMAILS=none` by default; allowlist checked per send | `PushNotificationsTest` |
| Deep-link injection | `safePushRoute` and router allowlist (events, tickets, orders, account); unknown routes go to Home; no tokens in links | Flutter tests |
| Password change by a stolen session | Needs the current password, or an e-mail-code sign-in within 30 minutes (same rule as the website's `otp_verified_at`) | `AccountApiTest` |
| Email takeover | New address must confirm a 6-digit code sent to it; throttled | `AccountApiTest` |

## 3. Push notifications: server setup (nothing configured yet)

External inputs needed: a Firebase project for **staging** (and a separate one for production later), plus the iOS APNs key uploaded to that project.

```
PUSH_ENABLED=true
PUSH_ALLOWED_EMAILS=qa.customer@example.test        # staging: synthetic accounts only; production "*" after approval
FCM_PROJECT_ID=<firebase project id>
FCM_CREDENTIALS_BASE64=<base64 of the service-account JSON>   # server secret, never in Git or the app
PUSH_QUEUE=push
PUSH_REMINDER_HOURS=24
```

- Queue worker: `php artisan queue:work --queue=push,default` (or a separate supervisor program for `push`).
- Scheduler: `* * * * * php artisan schedule:run`. This drives `mobile:event-reminders` every hour.
- Migration: `2026_12_29_000001_create_mobile_account_and_push_tables` is additive (4 new tables). It is still a production schema change, so it needs approval.
- App build: pass `FIREBASE_PROJECT_ID`, `FIREBASE_SENDER_ID`, `FIREBASE_API_KEY`, `FIREBASE_ANDROID_APP_ID`, `FIREBASE_IOS_APP_ID` as `--dart-define`s. Without them, push stays off in the app and the settings screen says so.
- iOS: the APNs auth key (`.p8`) must be uploaded in Firebase console → Cloud Messaging. The App ID needs the Push Notifications capability (see `13`).
- Verified so far: delivery logic, dedupe, retries, preferences, allowlist and payload contents, all with a **fake** FCM client. **No real FCM message has been sent.**

## 4. Account deletion: operations

Requests come from two places, through the same code path (`AccountDeletionService`):

- **The app:** Profile → Delete account (`POST /me/deletion-request`, source `app`).
- **The public web page:** `https://tkthouse.com/account/delete` (source `web`). This is the link Google Play asks for. It works without the app and without signing in. The customer enters their e-mail, gets a 6-digit code (`AccountDeletionCodeMail`), then enters it and ticks a confirmation box.
  - The code has the same limits as the website sign-in codes: 10 minutes, single use, stored hashed, bound to the browser session, 5 wrong tries, 30 s cooldown, 5 sends per hour per e-mail and 30 per hour per IP.
  - Codes are kept in a separate store and **cannot sign anyone in**.
  - Unknown and staff e-mails get the same answer as real ones, and no e-mail is sent.

Each request records one open `account_deletion_requests` row (repeats are not duplicated), signs the account out everywhere (app tokens, push devices, web sessions, remember-me), stops push, freezes the API's e-mail and password changes, e-mails the customer that it was **received, not yet deleted**, and alerts staff in the admin bell.

Staff review it in **Customers → Deletion requests** (permissions `account-deletions.view` / `.process`): Pending → In review → Completed, or on hold / closed for a documented reason. Completion erases or anonymises personal data in one locked transaction and keeps orders, payments and invoices without it; it is refused while tickets for upcoming events, unpaid orders or refunds in flight exist. Full description, data matrix, admin procedure and open policy decisions: **`14-account-deletion.md`**.

**Still needed:** the policy decisions in `14` §8 (handling period, public timeframe, retention periods, legal review of the texts) and a staging run with a queue worker and the scheduler.

## 5. Regression evidence (this branch, local, isolated SQLite)

- Laravel full suite on this branch: 929 tests (with the account-deletion system), 60 failing.
- The same suite on `main`, run the same day: 793 tests, the **same 60 test IDs** failing.
- Result: **0 new failures.** The 60 are pre-existing and date-dependent (fixtures with past or future event dates).
- API suite: 108/108. New tests: Account 7, Push 13, Ticket switches 5, Account-deletion page 8, Account-deletion workflow 15.
