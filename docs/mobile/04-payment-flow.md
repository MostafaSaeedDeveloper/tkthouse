# 04 — Payment flow (architecture only — not implemented)

**Phase 1 contains no payment code.** In the app, the Book button opens a clearly labelled "Checkout is coming soon" screen that books and charges nothing. This document is the design for Phase 2. It must be reviewed before any code touches checkout or payments, because those paths serve live events.

## Non-negotiables
1. **No gateway secrets in the app.** No Paymob or Fawaterak API keys, HMAC secrets, integration IDs or iframe IDs in the binary, config files or remote config.
2. **The server creates the payment.** The app asks Laravel for a payment session and receives a hosted payment URL. It never talks to a gateway API.
3. **The server confirms the payment.** "Paid" comes only from the existing server-side verification: the Paymob HMAC callback plus transaction inquiry, the Fawaterak callback token plus status refresh, and the Fawaterak webhook. The app's return URL is a UI hint, never proof of payment.
4. **Reuse, don't fork.** Order creation, promo and fee calculation, `PaymentService::start()`, settlement, `OrderObserver` issuance and pending-payment expiry are called as they are. If a service needs a change, it is proposed separately, reviewed, and covered by the website's regression suite first.
5. **Idempotent.** Retrying "Pay" never creates a second order or a second charge.

## Sequence

```
App                         Laravel API                        Existing services                 Gateway
 │ POST /checkout/quote ───▶ CheckoutSelection + fee/promo calc (read-only)
 │◀── lines, fees, total, required attendee fields, methods
 │ POST /checkout/orders (idempotency_key) ─▶ existing order creation ─▶ Order(pending_payment, payment_link_token)
 │◀── order_number, payment_deadline_at
 │ POST /checkout/orders/{n}/payment ─▶ PaymentService::start(order, method) ─────────────────────▶ create session
 │◀── payment_url (hosted page), return_url
 │ open payment_url in an in-app browser tab (SFSafariViewController / Chrome Custom Tab)
 │                                                                 user pays on gateway page
 │                                    Paymob callback (HMAC + inquiry) / Fawaterak webhook ◀──────────
 │                                    → order paid → OrderObserver issues tickets → e-mails (unchanged)
 │ gateway redirects to https://tkthouse.com/app/payment-return/{n}
 │   ├─ app installed: universal/app link reopens the app
 │   └─ not installed or link fails: website page shows the order status
 │ GET /checkout/orders/{n}/status (poll with backoff, max ~2 min) ─▶ reads order status
 │◀── paid → show tickets   |   pending → "We're confirming your payment" + refresh   |   failed/expired → retry
```

### Why a hosted page in a browser tab (not a WebView, not a native SDK in Phase 2)
- It keeps card data out of the app (no PCI scope) and reuses the exact page the website uses.
- In-app browser tabs share the system browser's security UI and support 3-D Secure and wallet redirects. Embedded WebViews are discouraged by gateways and the stores for payments.
- Apple Pay through the gateway's hosted page follows the gateway's support. Native Apple Pay or Google Pay sheets would be a later phase with server-side token handling.

### Universal and app links
- `https://tkthouse.com/app/payment-return/{orderNumber}`: a new website route that only renders the order status (no writes). It is the fallback when the app is not installed.
- iOS: `apple-app-site-association` served from `/.well-known/` with `applinks` for `/app/*`, `/events/*` and `/tickets/*`. Android: `assetlinks.json` with the release signing certificate fingerprint. Both files are static and added only when the app ships. The signing fingerprint comes from the release pipeline, never the repo.
- The return link carries **no** payment data. The app treats it purely as "go check the status of order N", and the status endpoint requires the buyer's token.

## States the app must handle

| Server status | App UI |
|---|---|
| `awaiting_approval` (event requires booking approval) | "Request sent — we'll e-mail you when it's approved". No payment yet. |
| `pending_payment`, before the deadline | "Complete payment" (resume: calls `/payment` again, which reuses the order) |
| `pending_payment`, after the deadline | "Payment window passed" (`payment_overdue: true`). Expiry stays with the server's existing sweep. |
| `paid` | Success and tickets (they may take a few seconds to appear after issuance) |
| `failed` / `canceled` | Show the reason and offer a new attempt (new quote) |
| network loss after redirect | Order is safe server-side. On next launch, "My Orders" shows its true status. |

## Safety controls for go-live
- Feature flag `MOBILE_CHECKOUT_ENABLED` (default off) on the server. When off, the `/checkout/*` endpoints return `503` with `code: checkout_unavailable`, and the app falls back to "Book on website".
- Per-user and per-IP throttles matching the website (`checkout-store` 12/min, promo 30/min).
- Staging first, with gateway sandbox credentials configured **server-side only**. The fake provider (`PaymentSimulatorController`) is used for automated tests.
- Rollback: turn the flag off. No data migration is required.
