# 03 — API contract (v1)

Machine-readable spec: [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1). This document is the readable companion. Every endpoint marked **Implemented** exists (Phase 1, or Phase 2 for checkout) and has feature tests in `tests/Feature/Api/V1/`. Endpoints marked **Planned** are designed but return `404` until built.

## Conventions

| Topic | Rule |
|---|---|
| Base URL | `https://tkthouse.com/api/v1` (production), `http://10.0.2.2:8000/api/v1` (Android emulator, local) |
| Format | JSON only. Send `Accept: application/json`. Errors are never HTML. |
| Auth | `Authorization: Bearer <token>` (Sanctum personal access token, format `<id>\|tkt_<random>`) |
| Language | `Accept-Language: ar` or `en` (default `en`). Labels from the server follow it where translations exist. |
| Money | Always a server-computed object: `{"amount": "1500.00", "currency": "EGP"}`. `amount` is a decimal string. The app never calculates prices. |
| Dates | Event dates are `YYYY-MM-DD` in `Africa/Cairo` (`timezone` is returned). Timestamps are ISO-8601 with offset. |
| Pagination | Laravel resource pagination: `data[]`, `links{first,last,prev,next}`, `meta{current_page,last_page,per_page,total,from,to,path}`. Use `?page=N&per_page=M` (default 12, max 50). |
| Unknown fields | Clients must ignore unknown fields. New fields can appear in v1 at any time. |
| Caching | Authenticated and error responses carry `Cache-Control: no-store`. |
| Rate limits | `429` with `Retry-After` header and `code: too_many_requests`. |

### Error envelope

```json
{ "message": "The login field is required. (and 1 more error)",
  "code": "validation_failed",
  "errors": { "login": ["The login field is required."], "password": ["The password field is required."] } }
```

| HTTP | `code` | Meaning |
|---|---|---|
| 401 | `unauthenticated` | Missing, invalid, revoked or expired token |
| 403 | `forbidden`, `account_disabled`, `account_not_permitted` | Staff accounts and disabled accounts cannot use the customer API (the token is revoked) |
| 404 | `not_found` | Unknown resource **or a resource that belongs to someone else** (ownership is never revealed) |
| 409 | `email_taken` | Registration e-mail already used |
| 410 | `registration_expired` / `gone` | Registration challenge expired |
| 503 | `checkout_disabled` | Mobile checkout is switched off |
| 422 | `validation_failed`, `invalid_credentials`, `invalid_code` | Input problems |
| 429 | `too_many_requests` | Throttled |
| 500 | `server_error` | Generic message, no internals |

---

## Auth — Implemented

| Method & path | Auth | Throttle | Description |
|---|---|---|---|
| `POST /auth/login` | — | 10/min/IP plus 5 failures per account and IP | Password login. Body: `login` (e-mail or username), `password`, `device_name?`. Returns a token. |
| `POST /auth/otp/request` | — | 6/min | Body: `email`. Always returns the same message and a `challenge_id` (no account enumeration). Sends the website's login code e-mail only if an eligible account exists. |
| `POST /auth/otp/verify` | — | 10/min | Body: `challenge_id` (48 chars), `code` (6 digits), `device_name?`. Marks the e-mail verified and releases matching guest orders exactly like the website OTP login. Returns a token. |
| `POST /auth/register` | — | 5/min (plus 5/h per e-mail, 30/h per IP) | Body: `name`, `email`, `phone` (international, e.g. `+201000000000`), `password`, `password_confirmation`. Same rules as the website. Returns `202` with a `challenge_id` and e-mails a code. No user is created yet. |
| `POST /auth/register/verify` | — | 10/min | Body: `challenge_id`, `code`, `device_name?`. Creates the user (verified e-mail) and returns a token: `201`, or `409 email_taken`, `422 invalid_code`, `410 registration_expired`. |
| `POST /auth/password/forgot` | — | 5/min | Body: `email`. Sends the website's reset link (active non-staff accounts only). Always the same response. The reset is completed on the website. |
| `POST /auth/logout` | Bearer | 120/min | Revokes the current token. |
| `POST /auth/logout-all` | Bearer | 120/min | Revokes all of the user's mobile tokens. |
| `GET /auth/tokens` | Bearer | 120/min | Lists the user's devices (`id`, `device_name`, `current`, `last_used_at`, `created_at`, `expires_at`). Never returns token values. |
| `DELETE /auth/tokens/{id}` | Bearer | 120/min | Revokes one of the user's own tokens (404 for others). |

Token response:

```json
{ "data": { "token": "5|tkt_…", "token_type": "Bearer", "expires_at": "2027-03-09T06:06:52+02:00",
    "user": { "id": 1, "name": "Demo Customer", "email": "demo.customer@example.test", "phone": "+201000000001",
              "email_verified": true, "has_password": true, "avatar_url": null, "created_at": "2026-12-09T05:55:52+02:00" } } }
```

Code challenges:

```jsonc
// POST /auth/otp/request (same response whether or not the account exists)
{ "message": "If this email can receive a code, it is on its way.", "data": { "challenge_id": "aZ…48 chars…", "expires_in": 600, "resend_after": 30 } }
// POST /auth/register → 202
{ "message": "A 6-digit code has been sent to your email. Enter it to complete registration.", "data": { "challenge_id": "…", "expires_in": 600 } }
```

## Account — Implemented (read-only)

| Method & path | Description |
|---|---|
| `GET /me` | Profile plus `stats{orders,tickets}`. |
| `GET /me/orders?status=all\|paid\|pending\|failed\|canceled\|refunded&page=` | Orders visible on the website's My Orders page, same tabs. Orders flagged `owner_unverified` are excluded. |
| `GET /me/orders/{orderNumber}` | Order detail: pricing (`subtotal`, `discount`, `promo_code`, `fees[]`, `total`), `payment_method` label, `items[]` with holder, issued `tickets[]`, `invoice_available`. |
| `GET /me/tickets?when=upcoming\|past\|all` | Tickets the user owns as buyer **or** as verified holder. **No QR payload or ticket number in lists.** |
| `GET /me/tickets/{uuid}` | One ticket. Includes `qr.payload` **only** when `qr.state = visible`. |

Order summary (list item):

```json
{ "order_number": "6917910333", "status": "paid", "status_label": "Paid", "status_variant": "success",
  "payment_status": { "label": "Paid", "variant": "success" },
  "placed_at": "…", "paid_at": "…", "payment_deadline_at": null, "payment_overdue": false,
  "event": { "id": 1, "slug": "midnight-frequencies", "name": "Midnight Frequencies", "status": "upcoming", "starts_on": "2026-12-21", "start_time": "21:00", "location": "…", "cover_image_url": "…" },
  "tickets_count": 2, "people_count": 2, "total": { "amount": "3780.00", "currency": "EGP" } }
```

`pricing.fees[]` comes from the stored `fees_breakdown`. For legacy orders without a breakdown, a single line `{"name":"Fees","amount":…,"derived":true}` carries the server-side difference, so the summary always reconciles.

Never returned: `payment_link_token`, gateway or transaction references, internal references, assignment, statistics flags, affiliate data, or ticket numbers outside the single-ticket QR.

Ticket (single):

```json
{ "data": { "id": "842b5ea8-…", "ticket_type": "VIP", "holder_name": "Demo Customer", "holder_email": "demo.customer@example.test",
    "status": "valid", "checked_in_at": null, "relationship": ["buyer"], "order_number": "6917910333",
    "price": { "amount": "1800.00", "currency": "EGP" }, "event": { … },
    "qr": { "state": "visible", "reason": null, "available_at": null, "payload": "00000100101", "format": "qr_code" },
    "issued_at": "…" } }
```

- `status`: `valid`, `used`, `canceled`, `refunded`, `event_ended`.
- `qr.state`: `visible` or `unavailable` (`reason` = the ticket status: `used`, `canceled`, `refunded`), with `locked` and `scheduled` reserved for the QR-schedule work (see `05-digital-tickets.md`). As on the website, a ticket for an ended event keeps its QR visible.
- `relationship`: `buyer`, `holder` (both are possible).
- `order_number` is shown to holders too, but holders cannot open the order (404) unless they are also the buyer.

## Events — Implemented (public)

| Method & path | Description |
|---|---|
| `GET /events?when=upcoming\|previous&q=&location=&date=YYYY-MM-DD&page=&per_page=` | Paginated list. `upcoming` = `active` events by date ascending; `previous` = ended (`sold_out`) events, most recent first. `inactive` and `archived` are never listed. |
| `GET /events/featured` | Up to 3 upcoming events (soonest first) for the home carousel. |
| `GET /events/locations` | Distinct locations of public events (for filters). |
| `GET /events/{slug}` | Event detail: description (`description_html`, sanitized with `SafeHtml`, and `description_text`), house rules, map URLs, gallery, lineup, ticket types, fees, `requires_booking_approval`, `share_url`. 404 for hidden events. |
| `GET /events/{slug}/ticket-types` | Ticket types only (for quick availability refresh). |

Ticket type:

```json
{ "id": 5, "name": "Day Pass", "label": null, "description": null, "color": "#0d6efd",
  "status": "available", "is_available": true,
  "price": { "amount": "1200.00", "currency": "EGP" }, "current_price": { "amount": "960.00", "currency": "EGP" },
  "discount": { "type": "percentage", "label": "20% off", "ends_at": "2026-12-14T00:00:00+02:00" },
  "is_couple": false, "gender": null, "quantity": { "min": 1, "max": 6, "step": 1 } }
```

`is_available` is `false` when the type is sold out **or** the event is not bookable (ended). Availability is status-based: there is no remaining-stock count on the platform, so none is exposed.

---

## Checkout and payment — Implemented (Phase 2, behind `MOBILE_CHECKOUT_ENABLED`)

Every endpoint below answers `503 checkout_disabled` while `MOBILE_CHECKOUT_ENABLED` is off, which is the default. The app then offers "Book on the website". The endpoints call the website's own checkout services; the mapping is in `08-checkout-architecture.md`. The app never computes a price and never talks to a gateway.

| Method & path | Auth | Throttle | Description |
|---|---|---|---|
| `POST /checkout/quote` | optional | 40/min | Body: `event` (slug), `items[{ticket_type_id, quantity}]`, `promo_code?`. Runs `CheckoutSelection` and `CheckoutPricing` exactly as the website does. Writes nothing. |
| `POST /checkout/buyer` | optional | 10/min | Body: `full_name`, `email`, `phone`. Signed in: checked against the account, returns `status: ready`. Guest: e-mails a 6-digit code and returns `status: verification_required`. |
| `GET /checkout/payment-methods?event=&checkout_token=` | customer | 30/min | Online methods offered now, from the website's payment routing: `{requires_approval, methods[{code,name,description,is_default}], checkout_token}`. Never keys or URLs. |
| `POST /checkout/orders` | customer | 12/min | Header `Idempotency-Key` (16–100 chars `[A-Za-z0-9_-]`). Places the order through `OrderPlacementService` with origin `mobile_app`. |
| `GET /me/orders/{n}/payment-methods` | owner | 30/min | `{can_pay, current, methods[]}`. Use it to resume or switch the method on an unpaid order. |
| `POST /me/orders/{n}/payment-session` | owner | 12/min | Body: `payment_method?`. Returns a single-use hand-off URL: `{url, expires_at, order_number, payment_method}`. |
| `GET /me/orders/{n}/payment-status` | owner | 60/min | Server-verified payment state. Poll after the browser closes. |

"optional" means no token or a valid customer token; an invalid token still gets `401`. "owner" means the order must belong to the token's customer. Any other order is a `404`.

### Quote

```json
POST /api/v1/checkout/quote
{ "event": "summer-nights", "items": [{"ticket_type_id": 12, "quantity": 2}], "promo_code": "EARLY10" }

200 { "data": {
  "event": {"slug": "summer-nights", "name": "Summer Nights", "requires_approval": false},
  "lines": [{"ticket_type_id": 12, "name": "Couple", "quantity": 2, "unit_price": {"amount":"800.00","currency":"EGP"}, "total": {"amount":"1600.00","currency":"EGP"}, "is_couple": true}],
  "holders": [{"index": 0, "ticket_type_id": 12, "ticket_name": "Couple", "is_couple": true, "position": 1, "fixed_gender": "male"}, {"index": 1, "...": "..."}],
  "people": 2,
  "subtotal": {"amount":"1600.00","currency":"EGP"},
  "discount": {"amount":"160.00","currency":"EGP"},
  "promo": {"code": "EARLY10", "discount": {"amount":"160.00","currency":"EGP"}},
  "fees": [{"name": "Service fee", "type": "percentage", "rate": 5, "amount": {"amount":"80.00","currency":"EGP"}}],
  "fees_total": {"amount":"80.00","currency":"EGP"},
  "total": {"amount":"1520.00","currency":"EGP"},
  "currency": "EGP", "quoted_at": "2026-12-09T18:00:00+02:00", "price_valid_until": null } }
```

Couple tickets count as 2 people and need even quantities, as on the website. The discount is capped at the subtotal, and fees are charged on the undiscounted subtotal. Both rules come from `CheckoutPricing`. `price_valid_until` is the next moment a timed ticket discount or the promo starts or ends, or `null` when the price has no scheduled change. The app re-quotes after it.

### Buyer (guest checkout)

A guest never chooses a password. For a new e-mail address, the server creates the same passwordless customer account the website's checkout creates, using the same lock. It then sends a sign-in code through `EmailOtpService`.

```json
POST /api/v1/checkout/buyer   (no token)
{ "full_name": "Sara Adel", "email": "sara@example.test", "phone": "+201000000000" }

200 { "data": { "status": "verification_required", "challenge_id": "…", "email_masked": "s***@example.test",
                "expires_in": 600, "resend_after": 30, "buyer": {"full_name": "Sara Adel", "email": "sara@example.test", "phone": "+201000000000"} } }
```

The app then calls the existing `POST /auth/otp/verify` with `challenge_id` and the code. That returns a normal customer token, and the rest of checkout uses it. Staff e-mail addresses are refused (`422`, field `email`). Guest codes are limited to 8 per hour per IP, plus the OTP service's own cooldown (`429 otp_cooldown` with `Retry-After`).

### Place order

```json
POST /api/v1/checkout/orders
Authorization: Bearer …
Idempotency-Key: 7f9c2b1e-4c55-4d0b-9a0e-1c2d3e4f5a6b
{ "event": "summer-nights", "items": [{"ticket_type_id": 12, "quantity": 2}], "promo_code": "EARLY10",
  "buyer": {"full_name": "Sara Adel", "email": "sara@example.test", "phone": "+201000000000"},
  "attendees": [{"name": "Sara Adel", "email": "sara@example.test", "phone": "+201000000000", "gender": "female"}, {"name": "Omar Adel", "gender": "male"}],
  "payment_method": "card", "checkout_token": "…", "expected_total": "1520.00" }

201 { "data": { "order": { "order_number": "TKT-…", "status": "pending_payment", "can_pay": true, "...": "OrderResource (detailed)" },
                "next_action": "pay", "replayed": false } }
```

- `next_action` is `pay` (open the payment session), `await_approval` (the event needs approval, so no payment yet) or `none`.
- A retry with the same key and the same body returns the first order with `200` and `replayed: true`. It never creates a second order.
- `expected_total` is the total the user saw. If the server's price differs, the order is refused with `409 price_changed`, and the app re-quotes and shows the new total.

### Payment session and status

```json
POST /api/v1/me/orders/TKT-…/payment-session   { "payment_method": "card" }
200 { "data": { "url": "https://tkthouse.com/app/pay/TKT-…?nonce=…&signature=…", "expires_at": "…", "order_number": "TKT-…", "payment_method": "card" } }

GET /api/v1/me/orders/TKT-…/payment-status
200 { "data": { "order_number": "TKT-…", "state": "pending", "order_status": "pending_payment", "tickets_ready": false,
                "payment_deadline_at": "…", "can_pay": true, "poll_after_seconds": 3, "checked_at": "…" } }
```

`state` is one of `paid`, `pending` (a payment attempt is open), `unpaid` (no attempt yet), `failed` (the last attempt failed), `review` (awaiting approval), `closed` (cancelled or rejected) or `other`. The hand-off URL is signed, works once and lives 10 minutes. It never contains the order's `payment_link_token`.

### Checkout error codes

| HTTP | `code` | When | App action |
|---|---|---|---|
| 400 | `idempotency_key_required` | Missing or malformed `Idempotency-Key` | Programming error; fix the client |
| 409 | `price_changed` | `expected_total` no longer matches | Re-quote and show the new total |
| 409 | `selection_unavailable` | Ticket type sold out, inactive, over max, or event no longer bookable (`errors` names the field) | Back to ticket selection |
| 409 | `payment_options_changed` | The routed payment method expired or changed | Reload methods |
| 409 | `idempotency_key_reused` | Same key, different body | Generate a new key |
| 409 | `already_paid` / `payment_expired` / `not_payable` | Payment session on an order that cannot be paid; body carries the status payload | Show the order state |
| 422 | `validation_failed` | Buyer, attendee, promo (`errors.promo_code`) or method problems | Show field errors |
| 429 | `checkout_in_progress` | Another order request for this customer is running | Wait and retry with the **same** key |
| 429 | `otp_cooldown`, `too_many_requests` | Code or rate limits | Honour `Retry-After` |
| 503 | `checkout_disabled` | Flag off | "Book on the website" |

## Account extras — Planned

| Method & path | Description |
|---|---|
| `GET /me/orders/{orderNumber}/invoice` | Signed, short-lived invoice PDF URL. Waits for the invoices branch, because `InvoiceService::ensure()` writes. |
| `PATCH /me` | Name and phone update (e-mail change keeps the website's OTP flow). |
| `GET /me/tickets/{uuid}/wallet` | Apple Wallet pass (after the wallet branch lands). |
| `POST /me/tickets/claim` | Guest-ticket claiming via an e-mailed code (see `05-digital-tickets.md`). |

There is **no** endpoint for changing a ticket holder, and none is planned for customers.

## Notifications — Planned (contract only)

| Method & path | Description |
|---|---|
| `POST /me/devices` | Register a push token: `platform` (`ios`/`android`), `push_token`, `app_version`, `locale`. Upsert per token. |
| `DELETE /me/devices/{pushToken}` | Unregister (also done automatically on logout). |
| `GET /me/notifications?page=` | Paginated in-app notifications: `id`, `type` (`order_paid`, `ticket_ready`, `qr_available`, `event_reminder`, `event_changed`, `refund_processed`), `title`, `body`, `data{order_number?, ticket_id?, event_slug?}`, `read_at`, `created_at`. |
| `POST /me/notifications/{id}/read`, `POST /me/notifications/read-all` | Mark read. |
| `GET /me/notifications/unread-count` | Badge count. |
| `GET /me/notification-preferences`, `PUT /me/notification-preferences` | `{ "push": {"orders": true, "reminders": true, "marketing": false}, "email": {"marketing": false} }`. Transactional e-mails cannot be disabled. |

Push sending must hook into the existing notification events **after** they are delivered by mail, behind a feature flag, and never from the request path of payment callbacks.
