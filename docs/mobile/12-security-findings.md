# 12 · Security findings, switches and server setup (push, account)

**Nothing here is deployed.** Every switch below defaults to today's behaviour. Turning any of them on in production is a separate decision. It needs a named approver and the rollout steps listed with it.

## 1. Findings on the LIVE website (pre-existing, not caused by the app)

| ID | Severity | Finding | Status in this branch |
|---|---|---|---|
| **S2** | **Critical: report for an urgent, separately approved release** | `GET /t/{ticketNumber}` needs **no authentication**. It mints a signed PDF URL for **any** ticket number. Ticket numbers are predictable (order id, item id, seat). Anyone can enumerate numbers and download other customers' tickets, including the holder's name and a working QR code. This affects the live site today, whether or not the app ships. | Fix built, **off**: `TICKET_SHORT_LINK_MODE=verify\|disabled`. New WhatsApp links carry `?k=` (HMAC of the number with `APP_KEY`, 20 chars). |
| **S1** | Critical | The QR payload is the ticket number, so it is guessable. A forged QR for a neighbouring ticket scans as valid if that ticket has not been used yet. | Fix built, **off**: `TICKET_SECURE_QR_PAYLOAD=true` gives new tickets `TKH-` + 26 random characters; `TICKET_SCANNER_STRICT=true` refuses a secure ticket presented by its number. Old tickets keep scanning. |
| **S3** | High | QR images are drawn by the third party `api.qrserver.com`. The QR payload is sent to that third party, and e-mails and PDFs break when it is down. | Fix built, **off**: `TICKET_QR_RENDERER=local` (`chillerlan/php-qrcode`, same payload, same size). The app already draws QR codes on the device. |
| S4 | Medium | CORS allows `*` on `api/*`. This is acceptable with bearer tokens and no cookies. | Review `config/cors.php` before any web client is added. |
| S5 | Info | 60 pre-existing test failures on `main` (date-dependent). | Unchanged. Re-measured 2026-12-10 against a same-day pristine `main`: identical 60, this branch adds 0. |

Tests: `tests/Feature/TicketSecuritySwitchesTest.php` (5). Each switch is tested off (exact old behaviour) and on.

### Recommended rollout (each step needs approval; nothing here has been done)

1. **S2, urgent.** Deploy with `TICKET_SHORT_LINK_MODE=legacy` (no change), so new WhatsApp links already carry `k=`. After the longest link lifetime that matters (links sent for events still upcoming), switch to `verify`. Old links without `k=` then return 404, and customers use their account, e-mail or the app. `disabled` is the strictest option. Optionally add a `throttle` on `/t/` straight away as a stop-gap; that change is not built.
2. **S3.** `TICKET_QR_RENDERER=local`. The images are identical in content, so there is no scanner impact. Check one e-mail and one PDF on staging first.
3. **S1, in two steps.**
   - `TICKET_SECURE_QR_PAYLOAD=true` for new tickets. The scanner already looks up by `qr_payload`, so both formats scan. Test this with the real scanner device on staging.
   - After the events with old tickets are over, set `TICKET_SCANNER_STRICT=true`.
   - Already-issued tickets are never rewritten.
4. **Rollback.** Set the env value back and run `php artisan config:clear`. No data migration is involved.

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
