# 03 — API contract (v1)

Machine-readable spec: [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1). This document is the readable companion. Every endpoint marked **Implemented** exists in Phase 1 and has feature tests in `tests/Feature/Api/V1/`. Endpoints marked **Planned** are designed but return `404` until built.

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

## Checkout — Planned (Phase 2, contract only)

The app never computes prices and never talks to a gateway. All amounts come from `quote`. See `04-payment-flow.md`.

| Method & path | Description |
|---|---|
| `POST /checkout/quote` | Body: `event_slug`, `items[{ticket_type_id, quantity}]`, `promo_code?`. Runs the same `CheckoutSelection` rules and fee and promo calculation as the website. Returns line items, discount, fees, total, the per-ticket attendee fields required, and the allowed payment methods. Writes nothing. |
| `POST /checkout/promo` | Validates a promo code against a quote. Same response as `quote`. |
| `GET /checkout/payment-methods?event_slug=` | Active methods (`code`, `label`, `type`: `card`/`wallet`/`apple_pay`). No keys. |
| `POST /checkout/orders` | Body: quote input plus `buyer{name,email,phone}`, `attendees[]`, `payment_method`, `idempotency_key` (UUID). Creates or reuses a `pending_payment` order through the **existing** checkout service. Same `idempotency_key` gives the same order. Returns `order_number`, `status`, `payment_deadline_at`. |
| `POST /checkout/orders/{orderNumber}/payment` | Starts or resumes payment through `PaymentService::start()`. Returns `{ "payment_url": "https://…", "expires_at": "…", "return_url": "https://tkthouse.com/app/payment-return/{orderNumber}" }`. |
| `GET /checkout/orders/{orderNumber}/status` | Poll after returning from the gateway: `pending_payment`, `paid`, `failed`, `expired`, `awaiting_approval`. Server-confirmed only. |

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
