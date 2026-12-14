# 18 — Finalization, integration and QA: gap analysis (Dec 2026)

Status: **Draft PR #176. Nothing deployed, merged, published or switched on.** The authoritative launch verdict is in
`docs/store-compliance/FINAL_RELEASE_READINESS.md`. This file records what was audited in the finalization round,
what was found and what was changed.

Evidence words: **tested** = an automated test ran and passed (says where); **CI** = it ran in GitHub Actions on the
named commit; **mock** = against a test double, never a real provider; **not tested** = no evidence.

## 1. Backend baseline

| Item | Finding | Action |
|---|---|---|
| `main` moved to `1ce4cb7` (Fawaterk API v3 next to v2, per-attempt version binding; the scanner check-out feature was added and reverted) | The mobile branch was behind | Merged `main` into the branch. No conflicts. The hotfix branch (PR #178) still merges cleanly into the new `main` (checked with `git merge-tree`). |
| Fawaterk v3 and the app | The app never talks to a gateway. Its hand-off opens the website route `front.orders.payment.gateway` → `PaymentService::start`, the same code as website orders. The method list comes from the same routing service, and status comes from `PaymentService::refresh`. | **No app change needed.** Added `tests/Feature/Api/V1/MobileFawaterakV3Test.php` (mock of the documented v3 contract): an app order through a v3 merchant creates a `v3` attempt with server prices and the website's return URLs. The "success" redirect alone pays nothing, and a forged webhook is refused. The signed webhook or a later poll verifies it, tickets are issued once, and paying again is refused. **This is not a Fawaterk sandbox test.** |
| Website scanner workflow on `main` | Two steps. Reading a QR calls `scannerLookup` (no change), which shows the ticket with a **Check In** button. The button calls `scannerStatus` → `TicketCheckIn::apply`. There is no check-out or reset (reverted in `e9f4852`). | See §2. |

## 2. Staff scanner: conflict found and corrected

**Conflict.** The app's first version (`POST /staff/events/{id}/scan`) looked the ticket up **and** checked it in
on one request. A QR read by the camera therefore admitted the ticket. The approved website workflow never does that.

**Correction (backend and app):**
- `POST /staff/events/{id}/lookup` finds the ticket with the shared `TicketCheckIn::find` and changes nothing. It
  returns `ready` (`can_check_in: true`), `already_checked_in`, `canceled`, `refunded`, `wrong_event` or `not_found`,
  and logs `lookup_*` rows like the website.
- `POST /staff/events/{id}/check-in` is the explicit staff action. It finds the ticket again under the same rules and
  calls `TicketCheckIn::admit` under a row lock, the website's engine.
- The `/scan` endpoint was removed.
- The app shows **"Valid ticket — not checked in yet"** in blue with **Check in** and **Don't check in — scan next**.
  Green appears only for the server's `admitted`. The card never times out into an admission.

**Deliberately not built:** check-out, undo, reset, re-entry, multi-day entry, event-day entitlements, gate management
and offline check-in.

**Tests:**
- `StaffScannerApiTest`: 11 tests, SQLite and local MariaDB. They cover: lookup changes nothing; check-in only through
  the separate call; refused at lookup and at check-in; a cancel between the two steps; legacy and secure codes; two
  devices; the manual rate limit; the summary; and that no scan, check-out or reset route exists.
- Flutter: 14 controller tests, 10 widget tests and a demo test.
- The integration test on the Android emulator and iOS simulator now goes through ready → Check in → admitted (CI).

## 3. Customer journeys (audit result)

| Area | State in the app | Evidence | Gap / action |
|---|---|---|---|
| Home: featured, upcoming, cards, image, date/location, "from" price, sold-out, skeletons, empty and error states | Built | widget tests; demo tour on the emulator and simulator (CI) | — |
| Events: list, search, pagination, pull to refresh | Built. Filters only where the API supports them; no categories (the website has none) | widget tests | — |
| Event details: single/multi-day, ticket types with admin-editable names, sold out, quantity limits, couple tickets, ended or unavailable | Built. Rules come from the server quote | widget tests; `CheckoutApiTest` (quantity, couple, availability) | — |
| Auth: register, login, e-mail code, password recovery, logout, session restore, token expiry, profile, e-mail change, password change | Built | `AuthApiTest`, account API tests, Flutter auth tests | — |
| Guest checkout (passwordless e-mail code) | Built, same as the website | `CheckoutApiTest` | — |
| Account deletion: request and status | Built | 38 deletion tests | The web page is not live (B3) |
| Checkout: server quote, idempotency, no duplicate orders, price change, sold out, draft restore, pending orders, safe retries | Built. No price logic in Flutter | `CheckoutApiTest` (steps 1–15), `CheckoutParityTest`, Flutter checkout tests | — |
| Checkout switch | `MOBILE_CHECKOUT_ENABLED=false` (default) makes every checkout endpoint answer 503 `checkout_disabled`; the app shows "book on the website" | tested | Stays **off** until the staging and sandbox journeys pass (B2) |
| Payments: hand-off, Custom Tabs / Safari, return and resume, polling, failed, canceled, pending, already paid, app killed, browser closed | Built. Success only from Laravel's verified status | `CheckoutApiTest` (fake gateway), `MobileFawaterakV3Test` (v3 mock), Flutter payment tests, real-API journey on the emulator and simulator with the fake gateway (CI) | **Paymob and Fawaterk sandbox not run** (no credentials, B2) |
| Orders and tickets: lists, details, statuses, retry, totals, holders, QR, PDF, sharing, canceled and refunded states, ownership | Built. QR comes from the server and keeps the same format | API tests; Flutter tests | — |
| Push: token register/refresh, delete on logout, preferences, foreground/background, tap → screen | Built. Transactional only | `PushNotificationsTest`; Flutter push tests | **Never reached a device** (no Firebase/APNs project, B4) |
| Localisation | EN and AR have the same 100% key set (checked: 0 missing, 0 untranslated); RTL; Cairo font for Arabic; the language choice persists | l10n check; AR widget tests and screenshots | — |
| Staff scanner | Two-step flow, AR/EN, statistics, session expiry, kill switch | §2 | Physical camera not tested (B5) |

## 4. Native configuration (audit result)

| Item | Android | iOS | Gap |
|---|---|---|---|
| Id / name | `com.tkthouse.app` (demo `…demo`) / "TKT House" | `com.tkthouse.app` / "TKT House" | — |
| Permissions | INTERNET, POST_NOTIFICATIONS, **CAMERA** (staff scanner, `required=false`), plus Firebase's | camera and notification usage strings | Store forms updated for the camera (readiness doc §4/§5) |
| Production config | `config/production.json` → `https://tkthouse.com/api/v1`. `AppConfig.validate()` refuses http, localhost and `.invalid` outside development | same | — |
| Signing | A `prod` release refuses to build without the upload key (no key in Git) | no certificates | L8 |
| App Links / Universal Links | handled in the app; `.well-known` templates ready | Associated Domains not added until AASA is live | B6 |
| Privacy manifest | n/a | `PrivacyInfo.xcprivacy` | Check on the first upload |

## 5. Security review (this round)

- **Fixed:** the scanner admitted a ticket on a QR read (§2).
- Staff and customer tokens are kept apart. There is no scanner grant through app config. The scan log stores the
  ticket number only. Unknown codes are logged without the scanned value.
- The app cannot mark an order paid. The redirect is not trusted. The hand-off link is signed, single-use and
  bound to its owner (all tested).
- No secrets or signing keys are in the repo. Dev URLs only exist behind the development config, and release builds
  validate their config.

## 6. What remains (by category)

| Item | Category |
|---|---|
| Paymob and Fawaterk v3 **sandbox** runs | missing credentials + missing external service config (staging host) |
| Staging deployment and the app journeys against it | awaiting owner approval + missing external service config |
| Website release (ticket security, deletion page) | awaiting owner approval |
| Push on devices (Firebase project, APNs key) | missing external service config |
| Physical Android phone and iPhone: payments, push, printed-QR scanning | missing device testing |
| Signed AAB (upload key), signed IPA / TestFlight (Apple certificates) | missing credentials |
| Store listings, Data safety, App Privacy, content rating, reviewer access | awaiting owner approval |
| Legal texts (privacy, terms "TicketEasy" correction, deletion policy) | awaiting owner approval |
| `.well-known` files on the live site | awaiting owner approval |
| Turn on `MOBILE_CHECKOUT_ENABLED` / `MOBILE_STAFF_SCANNER_ENABLED` in production | awaiting owner approval (after the checks above) |

Nothing in this list is a missing implementation.
