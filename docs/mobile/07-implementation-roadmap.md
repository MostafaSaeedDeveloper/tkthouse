# 07 — Implementation roadmap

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

### Flutter (branch `claude/mobile-flutter-foundation`, folder `mobile/`)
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
| Checkout and payment | Design only (`04`). Touches live checkout and payment paths, so it needs review and approval. |
| Invoice endpoint | `InvoiceService::ensure()` writes invoice numbers, and the invoices branch is still WIP. |
| QR schedule (locked/scheduled) | Reverted on `main`; pending on `gallant-turing`. The contract and app already support it. |
| Push notifications | No push infrastructure exists yet. Contract only. |
| Fixes for S1–S3 (predictable QR, unauthenticated `/t/` PDF link, third-party QR renderer) | They change ticket issuance and scanning, which are shared live components. Fixing them needs explicit approval. |

## Phase 2 — recommended next (in order)

1. **Security fixes S2 and S3** on the website (small, high value): sign `/t/` links at send time and render QR codes locally. Then **S1** (unguessable QR tokens with dual-accept at the scanner) behind a flag.
2. **Device testing pipeline:** CI with an Android emulator (GitHub Actions `reactivecircus/android-emulator-runner`) and a macOS runner for the iOS simulator. Integration tests against staging with synthetic data.
3. **Checkout read path:** `POST /checkout/quote`, `/promo`, `/payment-methods`, all writing nothing and reusing `CheckoutSelection` and the fee and promo calculations. Ticket selection UI.
4. **Checkout write path behind `MOBILE_CHECKOUT_ENABLED`:** order creation with an idempotency key through the existing service, `PaymentService::start()`, hosted payment page in an in-app browser tab, status polling, universal and app links with the website fallback. Staging with gateway sandbox keys held server-side.
5. **QR schedule** once product confirms the rule (merge `gallant-turing` logic into `MobileTicketPresenter`).
6. **Notifications:** device registration, in-app list, preferences. FCM/APNs sending from existing notification events behind a flag.
7. **Invoices and Apple Wallet** endpoints after their branches land.
8. **Store readiness:** app icons and splash assets from brand files, privacy manifest, signing in CI secrets (never in the repo), crash reporting with PII scrubbing, store listings.

## Release gates (every phase)
- Website regression suite: no new failures compared with the pinned baseline.
- No changes to checkout, payment, issuance or webhook code without a separately approved PR.
- Staging sign-off with synthetic data. No production writes during testing.
