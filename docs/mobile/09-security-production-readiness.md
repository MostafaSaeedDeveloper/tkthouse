# 09 — Security and production readiness (Phase 2)

**Status: not production-verified.** Nothing in Phase 2 has been deployed, merged into `main`, or run against a production database, a real gateway account or a real customer. Every payment in testing went through the **fake gateway**. Automated tests passing does not authorise a deployment.

## 1. Implemented and tested (automated, isolated SQLite DB, fakes)

| Area | Evidence |
|---|---|
| Quote: selection rules, couples, max per order, inactive and sold-out types, ended events, timed discounts, promo cap, fees on the undiscounted subtotal | `CheckoutApiTest` |
| Promo codes: valid, invalid (`422 errors.promo_code`), cap at subtotal | `CheckoutApiTest` |
| Guest checkout: passwordless account for a new e-mail, existing account reused, code e-mailed (Mail/Notification fakes), the same answer for new and existing e-mails, staff and disposable e-mails refused | `CheckoutApiTest` |
| Guest code rate limit (8/hour/IP) and OTP cooldown | Implemented; the cooldown is `EmailOtpService`'s own (website-tested). The mobile limit has **no dedicated test**. |
| Signed-in buyer must use the account e-mail | `CheckoutApiTest` |
| Order placement through `OrderPlacementService` with origin `mobile_app`; approval events give `await_approval` | `CheckoutApiTest` |
| Idempotency: replay returns the same order, a different body gets `409`, a missing key gets `400`, concurrent requests get `429` | `CheckoutApiTest` |
| `expected_total` mismatch gives `409 price_changed` | `CheckoutApiTest` |
| Payment methods: online only, routing reservation bound to the customer, a stolen `checkout_token` is ignored | `CheckoutApiTest` |
| Payment session: ownership (`404` for others), `already_paid`, `payment_expired` (runs the existing expiry), bad method `422` | `CheckoutApiTest` |
| Hand-off URL: signed, single use (second visit `410`), wrong order or tampered signature refused, no `payment_link_token` in the API response, `no-referrer` | `CheckoutApiTest` |
| Payment status: `pending`, `failed`, `paid`, `review`, `closed` from the fake gateway; full booking → fake payment → existing `OrderObserver` issues the tickets → visible in `/me/tickets` | `CheckoutApiTest` |
| The app cannot mark an order paid; a forged gateway callback does not pay a mobile order | `CheckoutApiTest` |
| Flag off: every endpoint `503 checkout_disabled`, `/app/pay` `503` | `CheckoutApiTest` |
| Website rule parity: buyer, attendee and confirmation-state rules equal the website controller's | `CheckoutParityTest` (4) |
| API suite | **86 tests, 790 assertions, all passing** (51 Phase 1 + 35 Phase 2) |
| Website regression | Full suite **879 tests**: the same **60 failures** that already fail on pristine `main`, **0 new failures** |
| Flutter | `flutter analyze` clean; **52/52 tests** (22 checkout: controller unit tests and widget tests for the full guest flow, couples, Arabic RTL at 320 px, flag off, validation, every payment state, double-tap guard, resume banner) |

## 2. Implemented but not device-tested

**No Android emulator or iOS simulator was available** (Linux container without the Android SDK or KVM; no macOS). No user device was attached. The following are implemented and covered by Dart tests with fakes, but have **never run on a phone**:

- Opening the hand-off URL in Chrome Custom Tabs (Android) and the in-app Safari view (iOS) through `url_launcher` `inAppBrowserView`, and the external-browser fallback.
- `AppLifecycleListener` resume, then the status poll after returning from the browser.
- `flutter_secure_storage` draft persistence across a process kill (Keychain / EncryptedSharedPreferences).
- The Android manifest `<queries>` for Custom Tabs.
- Arabic RTL on real fonts and screen sizes.

The screenshots in `mobile/docs/screenshots/` come from a Flutter **web** build in Chromium against a local API with synthetic data. They show the UI; they are **not** a device test.

## 3. Sandbox-tested

**None.** No Paymob or Fawaterak sandbox credentials were used. The hand-off ends on the website's existing payment page, so the gateway part is the website's already-running code. The mobile path into it still needs a sandbox run.

## 4. Requires production (or staging) credentials and approval

- Paymob and Fawaterak sandbox keys on a **staging** server, to run one payment per method: success, declined, abandoned, late callback, webhook only.
- Release signing for Android and iOS, plus `assetlinks.json` / `apple-app-site-association`, before universal links.
- Turning on `MOBILE_CHECKOUT_ENABLED` anywhere. This is a production decision.
- Running the new migration (`mobile_checkout_requests`). It is additive, but it is still a production schema change.

## 5. Not yet implemented

| Item | Note |
|---|---|
| Automatic return to the app after payment | Pending approval (`08`). The app uses resume and polling instead. |
| Manual payment methods in the app | Website only in v1 |
| Pruning of old idempotency rows | Needs a scheduled command |
| Push notifications for payment or tickets | Phase 3 |
| Apple Pay / Google Pay native sheets | Only what the hosted gateway page offers |
| Fixes for ticket security findings S1–S5 | **Release blockers.** They need separate approval because they change issuance and scanning. |
| Device CI (Android emulator, iOS simulator) | Recommended before any store build |

## Threat review

| Threat | Control |
|---|---|
| Client-side price tampering | The server re-prices on order; `expected_total` must match; the app sends quantities only |
| Duplicate orders on retry or double tap | Idempotency key saved before sending; per-customer lock; unique DB index; client busy guards |
| Ordering in someone else's name | E-mail code required for every guest; signed-in buyer locked to the account e-mail; staff e-mails refused |
| Order enumeration or IDOR | Every per-order endpoint is scoped to the token's customer, and other orders return `404` |
| Payment-link theft | `payment_link_token` never leaves the server; hand-off nonce is random, hashed at rest, single use, 10 min, signed URL, `no-referrer`, `no-store` |
| Abuse of guest code sending | 8 codes/hour/IP, endpoint 10/min, OTP cooldown and attempt limits from `EmailOtpService` |
| Gateway secrets in the app | None. The app only opens an https URL on our domain. |
| Spoofed "paid" from the app | The app never reports payment. State comes from the server's gateway verification. |
| Feature exposure before approval | Flag defaults to off; everything returns `503` |
| Website regression | No website checkout, payment, callback, issuance, QR or scanner file changed; parity tests; full-suite comparison with baseline |

## Go-live checklist (each item needs a named approver)
1. Fix S1–S5, or accept them in writing.
2. Device test on at least one Android and one iOS device against staging.
3. Sandbox payments on staging for each gateway and method, including failures and late callbacks.
4. Deploy with the flag **off**, then run the migration with approval.
5. Turn the flag on for staff accounts or a test event first, if product wants a staged rollout. This needs a small change that has not been built.
6. Monitor `mobile_app` orders, payment attempts and expiry for the first event. Rollback is turning the flag off.
