# 04 — Payment flow (Phase 2, implemented behind a flag)

Phase 2 implements this flow behind `MOBILE_CHECKOUT_ENABLED`, which is off by default. It has been tested only with the **fake gateway** in automated tests and a local demo. Nothing here has been run against Paymob or Fawaterak sandbox or live accounts. See `09-security-production-readiness.md` for what is and is not verified.

## Non-negotiables (unchanged from the design, now enforced in code)
1. **No gateway secrets in the app.** The binary holds no keys, HMAC secrets, integration IDs or iframe IDs, and never sees the order's `payment_link_token`.
2. **The server creates the payment.** The app gets a short-lived, single-use hand-off URL on our own domain. That URL leads to the website's existing payment page, which starts the gateway session exactly as it does for website customers.
3. **The server confirms the payment.** "Paid" comes only from the existing verification: Paymob HMAC callback plus inquiry, Fawaterak callback or webhook plus status refresh. When the app returns from the browser, that is only a hint to ask the server.
4. **Reuse, don't fork.** The flow uses `OrderPlacementService`, `CheckoutRoutingService`, `PaymentService`, `PendingPaymentExpiryService`, `OrderObserver` issuance and `GuestOrderAccess` as they are. **No existing payment, callback, issuance, QR or scanner code was changed.**
5. **Idempotent.** Retrying "Pay" never creates a second order. The `Idempotency-Key` is stored with the order in the same database transaction.

## Sequence

```
App                              Laravel /api/v1                         Existing website code                Gateway
 │ POST /checkout/quote ───────▶ CheckoutSelection + CheckoutPricing (read-only)
 │ POST /checkout/buyer ───────▶ guest: passwordless account + EmailOtpService code
 │ POST /auth/otp/verify ──────▶ customer token
 │ GET  /checkout/payment-methods ─▶ CheckoutRoutingService::reserve (bound to this customer)
 │ POST /checkout/orders  (Idempotency-Key) ─▶ OrderPlacementService::place(origin: mobile_app)
 │◀── order (pending_payment), next_action: pay
 │ POST /me/orders/{n}/payment-session ─▶ PaymentHandoff::create → signed /app/pay/{n}?nonce= (10 min, single use)
 │ open URL in Custom Tabs / in-app Safari
 │      browser GET /app/pay/{n} ─▶ consume nonce → GuestOrderAccess::grant(session)
 │                                 → 302 front.orders.payment.gateway (website page, unchanged) ─▶ PaymentService ─▶ hosted page
 │                                                                                    user pays ◀──────────────────────────┤
 │                                          Paymob callback / Fawaterak webhook (unchanged) ◀──────────────────────────────┘
 │                                          → order paid → OrderObserver issues tickets → e-mails (unchanged)
 │      browser lands on the website confirmation page (unchanged)
 │ user returns to the app (closes the tab) → AppLifecycle resumed
 │ GET /me/orders/{n}/payment-status ─▶ PaymentService::refresh (throttled, same 2 s key as the website) → state
 │◀── paid → confirmation + tickets | pending → poll every 3 s (max 10) | failed → pay again | closed → book again
```

## Payment state machine (as the app sees it)

The server derives `state` from the order status and its latest payment attempt (`PaymentStatePresenter::state`). These are the same inputs the website's confirmation page uses.

```
                 POST /checkout/orders
                         │
          requires approval? ──yes──▶ [review] ──approved (admin)──▶ [unpaid]
                         │no                     └─rejected──▶ [closed]
                         ▼
                     [unpaid] ──payment-session + gateway attempt──▶ [pending]
                         ▲                                              │
                         │                         callback/refresh ────┼──── success ──▶ [paid] ──▶ tickets issued (tickets_ready)
                         │                                              │
                         └──── pay again ◀── [failed] ◀── declined ─────┘
   deadline passed (any of unpaid/pending/failed) ──existing expiry service──▶ [closed]
```

| `state` | Order status | App screen |
|---|---|---|
| `unpaid` | `pending_payment`, no attempt | "Complete payment" with Pay button |
| `pending` | `pending_payment`, attempt open | "Confirming your payment…", polls every `poll_after_seconds` up to 10 times, then a manual "Check again" |
| `failed` | `pending_payment`, last attempt failed | "Payment didn't go through", with Pay again and switch method |
| `paid` | `paid` | Confirmation; tickets shown once `tickets_ready` is true |
| `review` | `pending_approval` | "Request sent — we'll e-mail you" |
| `closed` | `canceled` / `rejected` | "This order is closed", with Book again |
| `other` | anything else | Shows the order page |

## Hand-off URL (why not give the app the gateway URL?)

- The website's payment page needs the order's `payment_link_token` or a session that `GuestOrderAccess` trusts. Giving the app that token would put a long-lived bearer secret in an app and in browser history.
- Instead, `POST /payment-session` stores a random nonce under `mobile-pay-handoff:sha256(nonce)` for 10 minutes and returns a **signed** URL `/app/pay/{n}?nonce=`. The first visit consumes the nonce, grants `GuestOrderAccess` to that browser session only, and redirects to the website page. A second visit, an expired link or a different order gets a `410` page telling the user to tap Pay again in the app.
- Responses carry `Referrer-Policy: no-referrer` and `Cache-Control: no-store`. The route lives in `routes/mobile-web.php`, so `routes/web.php` is untouched.

## Why Custom Tabs / ASWebAuthenticationSession and not a WebView
- Card data stays out of the app (no PCI scope), and the page is the exact one website customers use.
- System browser tabs support 3-D Secure, wallets and the browser's security UI. Gateways and the stores discourage embedded WebViews for payments.
- Store policy: event tickets are goods used outside the app, so external payment is allowed (Apple App Review Guideline 3.1.3(e); Google Play's payments policy for physical goods and services). Re-check both before submission.

## Returning to the app

Today the app **does not** rely on a redirect back. The gateway finishes on the website's confirmation page. When the user closes the tab, the app resumes and polls `payment-status`. If the user never comes back, the order's real state shows next time under My Orders and on the Home banner.

An automatic return through `https://tkthouse.com/app/payment-return/{n}` and universal/app links needs a change to the website confirmation or callback redirect, and the `apple-app-site-association` / `assetlinks.json` files. That touches live payment pages, so it is **pending approval** (see `08`).

## Error examples

```json
409 { "message": "The price changed. Please review your order.", "code": "price_changed" }
409 { "message": "This order is already paid.", "code": "already_paid",
      "data": { "order_number": "TKT-…", "state": "paid", "order_status": "paid", "tickets_ready": true, "can_pay": false, "...": "…" } }
409 { "message": "The time to pay for this order has run out, so it was cancelled. Please book again.", "code": "payment_expired",
      "data": { "state": "closed", "...": "…" } }
422 { "message": "The selected payment method is not available.", "code": "validation_failed",
      "errors": { "payment_method": ["The selected payment method is not available."] } }
429 { "message": "Your order is already being processed. Please wait a moment.", "code": "checkout_in_progress" }
503 { "message": "Booking in the app is not available yet. Please book on the website.", "code": "checkout_disabled" }
```

| Failure | What protects the customer |
|---|---|
| Network drops after `POST /checkout/orders` was sent | The app saved the `Idempotency-Key` first. The retry replays the same order (`replayed: true`). |
| Double tap on Pay | Client busy guard, plus a per-customer server lock (`checkout_in_progress`) |
| Price or discount changes between quote and order | `expected_total` check: `409 price_changed`, then re-quote |
| App killed in the browser | The draft holds the order number. On next launch, Home shows "Complete payment" and status comes from the server. |
| Gateway callback late | `payment-status` calls the website's `PaymentService::refresh` (throttled) and the app keeps polling |
| Deadline passes | The existing `PendingPaymentExpiryService` closes the order. `payment-session` answers `payment_expired`. |

## Safety controls for go-live
- `MOBILE_CHECKOUT_ENABLED` (default `false`). Off: every checkout endpoint and `/app/pay/*` returns `503`, and the app falls back to "Book on the website". **Rollback is turning the flag off**; the only schema change is the additive `mobile_checkout_requests` table.
- Throttles: quote 40/min, buyer 10/min plus guest codes 8/hour/IP, methods 30/min, orders 12/min, payment session 12/min, status 60/min.
- Staging first, with Paymob/Fawaterak **sandbox** credentials configured server-side only. Do one real sandbox payment per gateway and per method, including a declined card and a late callback, before the flag is turned on anywhere customers can reach it.
