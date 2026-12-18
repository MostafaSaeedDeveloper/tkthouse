# 08 — Checkout architecture (Phase 2)

The mobile checkout is a **thin API layer over the website's checkout**. There is no second pricing engine, no second order writer and no new payment code. Each endpoint calls the service the website's `CheckoutController` already uses. Where the website keeps a rule inside the controller itself, the mobile code copies it, and a parity test fails if the copies drift apart.

## Website service ↔ mobile endpoint mapping

| Mobile endpoint | Website code it reuses (unchanged) | Mobile-only code |
|---|---|---|
| `POST /checkout/quote` | `CheckoutSelection::build` (active types, max per order, couples = 2 people, bookable event), `CheckoutPricing::quote` (timed discounts, promo with cap, fees on the undiscounted subtotal) | `MobileCheckoutService::quote/present` (shape only) |
| `POST /checkout/buyer` | Passwordless account creation, same lock key `checkout-account:sha1(email)`; `EmailOtpService` (codes, cooldown, attempts) | `MobileBuyerIdentity`, `MobileCheckoutRules::buyer` (copy of `validateBuyer`) |
| `POST /auth/otp/verify` (Phase 1) | `EmailOtpService::verify`, `GuestOrderAccess` | Issues the Sanctum token |
| `GET /checkout/payment-methods` | `CheckoutRoutingService::reserve` / `methods` / `methodsWithoutReservation`, `OfferedMethods` | Filters to online methods; binds the reservation to `api:user:{id}` |
| `POST /checkout/orders` | `CheckoutSelection`, `CheckoutPricing`, `CheckoutRoutingService::consume`, **`OrderPlacementService::place`** (origin `mobile_app`), `OrderObserver` | Idempotency table, per-customer lock, `expected_total` check, `MobileCheckoutRules::attendees` (copy of `validateAttendees`) |
| `GET /me/orders/{n}/payment-methods` | `PaymentAccountResolver::forOrder`, `OfferedMethods::for` | Ownership check |
| `POST /me/orders/{n}/payment-session` | `PendingPaymentExpiryService::expireOrderIfNeeded`, `GuestOrderAccess::grant`, route `front.orders.payment.gateway` → `PaymentService` | `PaymentHandoff`, `/app/pay/{n}` |
| `GET /me/orders/{n}/payment-status` | `PaymentService::refresh` with the website's throttle key `order-refresh:{id}` (2 s), payment attempt `displayStatus()` | `PaymentStatePresenter` (copy of `confirmationState`) |
| Ticket issuance | `OrderObserver` on `paid` (unchanged); tickets appear in `GET /me/tickets` (Phase 1) | none |

## Components

```
app/Http/Controllers/Api/V1/CheckoutController.php        quote, buyer, payment-methods, orders
app/Http/Controllers/Api/V1/OrderPaymentController.php    per-order methods, payment-session, payment-status
app/Http/Controllers/Mobile/PaymentHandoffController.php  GET /app/pay/{n} (web middleware, signed, single-use)
app/Http/Middleware/EnsureMobileCheckoutEnabled.php       503 checkout_disabled when the flag is off
app/Http/Middleware/OptionalApiCustomer.php               guest or customer; bad token → 401
app/Services/Mobile/Checkout/                             MobileCheckoutService, MobileCheckoutRules, MobileBuyerIdentity,
                                                          PaymentStatePresenter, PaymentHandoff, IdempotencyConflict
app/Models/MobileCheckoutRequest.php + migration          (user_id, idempotency_key) unique, request_hash, order_id
routes/mobile-web.php                                     loaded from bootstrap/app.php; routes/web.php untouched
config/mobile.php → checkout.enabled / handoff_ttl_minutes (10) / idempotency_ttl_hours (48)
```

## Guest checkout

The requirement is "do not require registration just to purchase tickets". The website already handles guests by creating a **passwordless** customer account behind the scenes and protecting it with an e-mailed code. The app does the same:

1. `POST /checkout/buyer` without a token. For an unknown e-mail, it creates the passwordless account using the website's lock and rules. For a known e-mail, it uses the existing account and never reveals whether one existed. Either way, the server e-mails a code.
2. The app sends the code to `/auth/otp/verify` and gets a customer token. The user never sees a registration or password screen.
3. Orders are placed with that token, so every order has a verified owner, and the existing My Orders, guest-order access and ticket e-mails all work unchanged.

Why not order without verifying the e-mail? The website requires the code for the same reason: without it, anyone could place orders (and receive ticket e-mails and order access) in another person's name.

## Idempotency and concurrency

- The client generates a random `Idempotency-Key` per order attempt, **stores it before sending**, and reuses it on every retry. It only drops the key once the server has answered.
- The server takes a cache lock `api-checkout:{userId}`. A concurrent request gets `429 checkout_in_progress`.
- Inside the same DB transaction as `OrderPlacementService::place`, it inserts `mobile_checkout_requests(user_id, idempotency_key, request_hash, order_id)`. The unique index guarantees one order per key even if the lock is lost.
- A replay with the same key and the same body hash returns the original order (`200`, `replayed: true`). The same key with a different body gets `409 idempotency_key_reused`.
- Rows older than `idempotency_ttl_hours` can be pruned. No scheduler was added; see the pending items below.

## Parity tests

`tests/Feature/Api/V1/CheckoutParityTest.php` calls the website `CheckoutController`'s **private** `validateBuyer`, `validateAttendees` and `confirmationState`, plus its constants, by reflection. It runs them on the same inputs as `MobileCheckoutRules` and `PaymentStatePresenter`. If someone changes a website rule without the mobile copy, this test fails. That is the warning to update the mobile copy. It is not a reason to change the website.

## Production-sensitive changes (all additive)

| File | Change | Risk |
|---|---|---|
| `bootstrap/app.php` | `withRouting(then:)` loads `routes/mobile-web.php` with the `web` group | One new route `/app/pay/{n}`. It is signed, flag-gated and throttled. No existing route changes. |
| `routes/api.php` | New Phase 2 group, all behind `EnsureMobileCheckoutEnabled` | None while the flag is off (`503`) |
| `config/mobile.php` | `checkout` block, `enabled` defaults to `false` | None |
| `app/Http/Resources/Api/V1/OrderResource.php` | Adds `can_pay` | API-only resource, not used by the website |
| `database/migrations/2026_12_28_000001_create_mobile_checkout_requests_table.php` | New table | Additive. **Needs explicit approval at deploy time.** No existing table is altered. |

**Not changed:** website `CheckoutController`, `OrderPlacementService`, `CheckoutPricing`, `CheckoutSelection`, `CheckoutRoutingService`, `PaymentService`, gateway drivers, callbacks and webhooks, `OrderObserver`, ticket issuance, QR, scanner, expiry service, mail templates, `routes/web.php`.

## Pending approval (deliberately not done)

| Item | Why it waits |
|---|---|
| Automatic return to the app after payment (`/app/payment-return/{n}`, universal/app links) | Needs the website confirmation or gateway return URL to change, or new `.well-known` files. Those are live payment pages. |
| Moving `validateBuyer` / `validateAttendees` / `confirmationState` into a shared class | It would remove the copies but changes the website controller. The parity test covers the gap until then. |
| Pruning `mobile_checkout_requests` | Needs a scheduled command, and the production scheduler is out of scope. The table grows by one row per mobile order. |
| Manual payment methods (bank transfer, wallet screenshots) in the app | They need upload and review UI. v1 offers online methods only, and the website keeps the manual ones. |
| Per-event promo restrictions | The backend has none today. The app shows whatever the server accepts. |
| A different contact e-mail for a signed-in customer | The website ties the buyer e-mail to the account. Kept the same. |
| Editing an order after it is placed | Editing starts a new order. The old one stays unpaid and expires through the existing expiry service. |
| Ticket security findings S1–S5 (`01`) | Release blockers for the whole app. They change issuance and scanning and need separate approval. |
