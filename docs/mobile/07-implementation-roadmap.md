# 07 — Implementation roadmap

## Development workflow
All mobile work (Laravel API in `app/`, `routes/`, `tests/Feature/Api/`; Flutter app in `mobile/`; docs in `docs/mobile/`) lives on **one branch, `claude/adoring-allen-ypn81a`**, in **one draft PR (#176)**. The Flutter branch `claude/mobile-flutter-foundation` (PR #177) was merged into it by fast-forward and is superseded. PR #176 stays a draft and is **not merged into `main`** until the owner explicitly approves.

Run everything from the repository root:

```bash
php artisan test                      # Laravel: website suite + tests/Feature/Api/V1
cd mobile && flutter analyze && flutter test
```

## Phase 1 — completed (this work, not deployed)

### Backend (branch `claude/adoring-allen-ypn81a`)
- [x] Audit of `main` and pending branches, list of production-sensitive components, security findings (`01`).
- [x] Laravel Sanctum added. The token table migration is additive and guarded.
- [x] `/api/v1` with a JSON-only error envelope scoped to `api/*`.
- [x] Customer auth: password login, e-mail-code login (reusing `EmailOtpService` and `GuestOrderAccess`), registration with OTP, forgot password, logout, logout-all, device token list and revoke. Throttled. Staff and disabled accounts refused, and their tokens revoked.
- [x] Public events: list (upcoming/previous, search, location, date, pagination), featured, locations, details (lineup, gallery, house rules, fees), ticket types with status-based availability and timed discounts.
- [x] Read-only account: `/me`, My Orders (same tabs and visibility as the website, no expiry sweep on read), order detail (fees reconcile for legacy orders), My Tickets (buyer and verified holder), single ticket with the QR payload only when visible.
- [x] OpenAPI 3.1 spec (`openapi.yaml`) and contract (`03`), covering the planned checkout, payment, invoice, wallet and notification endpoints.
- [x] 51 feature tests, 412 assertions (`tests/Feature/Api/V1/`), including website isolation tests.

### Flutter (folder `mobile/`, same branch)
- [x] Flutter 3.50.2 / Dart 3.14.2 project (Android, iOS, web for screenshots). Riverpod 3, GoRouter 18, Dio 5, flutter_secure_storage 11, intl, qr_flutter, cached_network_image.
- [x] Dev, staging and prod config through `--dart-define-from-file` (public URLs only; HTTPS required outside dev).
- [x] Core: API client and error mapping, session-expiry handling, secure token storage, redacting logger, money and date formatting, locale switching (system/EN/AR), router with auth redirects and deep-link preservation.
- [x] Design system and UI kit (`06`), with the real logo and Inter/Cairo fonts.
- [x] Screens: splash, home, events list, event details, login (password and e-mail code), register, code verification, forgot password, account, My Orders, order detail, My Tickets, ticket detail with on-device QR. Checkout and Notifications are clearly marked "Not yet available" placeholders.
- [x] 30 tests (unit and widget): error mapping, request headers, money, config, log redaction, models, QR gating, auth flows and redirects, open-redirect guard, error and retry, RTL/LTR, 320 px and 430 px layouts in both languages.
- [x] Screenshots of the running app (web build) against the local API with synthetic data: `mobile/docs/screenshots/`.

### Verification
- Website regression suite: identical results before and after (793 → 844 tests). The same 60 failures are pre-existing on pristine `main` in 11 classes, with **0 new failures** and the same risky-test counts. The API branch fixes none and breaks none.
- `flutter analyze`: no issues. `flutter test`: 30/30 pass.

## Not done in Phase 1 (and why)

| Item | Reason |
|---|---|
| Android emulator / iOS simulator runs | Not available in this Linux container: no Android SDK or KVM, and no macOS/Xcode. The app was built and screenshotted as a Flutter **web** build in Chromium. This is **not** a device test. |
| Checkout and payment | Design only in Phase 1; implemented in Phase 2 behind a flag (below). |
| Invoice endpoint | `InvoiceService::ensure()` writes invoice numbers, and the invoices branch is still WIP. |
| QR schedule (locked/scheduled) | Reverted on `main`; pending on `gallant-turing`. The contract and app already support it. |
| Push notifications | No push infrastructure exists yet. Contract only. |
| Fixes for S1–S3 (predictable QR, unauthenticated `/t/` PDF link, third-party QR renderer) | They change ticket issuance and scanning, which are shared live components. Fixing them needs explicit approval. |

## Phase 2 — completed (booking, checkout, payment; not deployed, flag off)

### Backend (branch `claude/adoring-allen-ypn81a`)
- [x] `POST /checkout/quote`: server pricing through `CheckoutSelection` and `CheckoutPricing`, with promo codes. Read-only.
- [x] Guest checkout without registration: `POST /checkout/buyer` sends an e-mail code, then `/auth/otp/verify` returns a token. A passwordless account is created exactly as the website does it.
- [x] `GET /checkout/payment-methods` through the website's payment routing. Online methods only.
- [x] `POST /checkout/orders` through `OrderPlacementService`, with an `Idempotency-Key` (new additive table `mobile_checkout_requests`), a per-customer lock and a price-change guard.
- [x] Hosted payment: `POST /me/orders/{n}/payment-session` returns a signed, single-use `/app/pay/{n}` hand-off to the website's existing payment page.
- [x] `GET /me/orders/{n}/payment-status`: server-verified state using the website's `PaymentService::refresh`.
- [x] Tickets come from the existing `OrderObserver` issuance and are shown through Phase 1 `/me/tickets`.
- [x] Everything is behind `MOBILE_CHECKOUT_ENABLED` (default off).
- [x] 35 new tests: 31 API, plus 4 parity tests against the website controller's rules. The API suite has 86 tests. Full suite: 0 new failures against the baseline.
- [x] Docs: `03`, `04`, `08`, `09`, OpenAPI.

### Flutter (folder `mobile/`, same branch)
- [x] Six-step booking flow: tickets, buyer, e-mail code, attendees, review (promo, breakdown, method), payment and confirmation.
- [x] Payment in Custom Tabs / in-app Safari, with a status poll on resume.
- [x] Draft persistence for 24 h in secure storage, double-tap guards, network-retry with the same idempotency key, and "Complete payment" banners.
- [x] EN/AR with RTL. 22 new tests (52 in total).
- [ ] **Device testing**: not possible in this environment (no emulator, simulator or attached device). See `09`.

## Phase 3 — native builds, environments, device QA (done, not deployed)

Details and honest status: `10-native-builds-and-staging.md`.

- [x] Android: app id `com.tkthouse.app`, flavors dev/demo/staging/prod, "TKT House", official icons (adaptive + themed),
      dark native splash, INTERNET in release, notification permission declared only, backups off, HTTPS-only network
      config, predictive back, edge-to-edge, portrait phones, upload-key signing with a prod guard.
- [x] Offline demo build (installable on a phone without any server); demo APK compiled and inspected.
- [x] Payment browser: quiet server checks while the page is open; start-payment no longer possible from a link.
- [x] Deep links (custom scheme + App Links/Universal Links config and templates; **not verified** — needs the
      well-known files on the live site and device tests).
- [x] Staging template, safe synthetic seeder with guards; CI workflow (private artifacts, no deploy).
- [x] iOS project identifiers/plist (not compiled: needs macOS).
- [ ] Staging server (needs an approved host/URL), device QA on real phones, iOS build/TestFlight, App Links publishing.

## Phase 4 — recommended next (in order)

1. **Release blockers:** security fixes S2, S3 and then S1 (`01`), each in its own approved PR.
2. **Device CI and staging:** Android emulator and iOS simulator CI (runners with KVM / macOS). A staging server with Paymob and Fawaterak **sandbox** keys. Sandbox runs for every method, including failure and late-callback cases (`09` §4).
3. **Return-to-app:** `/app/payment-return/{n}` plus verified App Links/Universal Links (config ready, see `10`), once the change to the website return page is approved (`08`).
4. **Notifications:** device registration, in-app list, push for `order_paid` and `ticket_ready`.
5. **Housekeeping:** pruning of `mobile_checkout_requests`, and a shared validation class to replace the mobile copies, if approved.
6. **QR schedule, invoices, Apple Wallet**, after their branches land.
7. **Store readiness:** privacy manifest, the real upload key in CI secrets, crash reporting with PII scrubbing, listings.

## Release gates (every phase)
- Website regression suite: no new failures compared with the pinned baseline.
- No changes to checkout, payment, issuance or webhook code without a separately approved PR.
- Staging sign-off with synthetic data. No production writes during testing.
