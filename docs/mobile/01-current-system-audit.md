# 01 — Current system audit (Phase 1)

Scope: the Laravel 12 / PHP 8.3 website at `main` (`1eb09c8`, "Add timed discount support for event tickets") plus the open branches and pull requests that change customer-facing behaviour. **Nothing was merged, deployed or run against production.** The audit was done on a local checkout with an in-memory or scratch SQLite database and synthetic data only.

## 1. Production-sensitive components (do-not-touch list)

These are the components that move money, issue tickets or send messages. Phase 1 treated them as read-only.

| Area | Main files | Phase 1 |
|---|---|---|
| Checkout and order placement | `CheckoutController`, `app/Services/Checkout/*` (`CheckoutSelection`, `CheckoutIdentity`, promo/fee calculation) | Not changed. Not called by the API. |
| Payment start and settlement | `app/Services/Payments/PaymentService`, `PaymobService`, `FawaterakService`, `PaymentController` (`paymobCallback`, `fawaterakCallback`), `FawaterakWebhookController`, `PaymentSimulatorController` | Not changed. Not called by the API. |
| Ticket issuance | `OrderObserver` (issues tickets when an order becomes `paid`), `TicketIssuanceService` | Not changed. The API only reads `issued_tickets`/`tickets`. |
| Pending-payment expiry | `PendingPaymentExpiryService` (also run as a sweep from the website's My Orders page) | Not changed, and **not** run by API reads (the API shows `payment_overdue` instead). |
| Refunds | `PaymentRefund`, `PaymentRefundTicket`, `Ticket::isRefundCanceled()` | Not changed. Read only to show refunded state. |
| Invoices | `app/Services/Invoices/InvoiceService` (`isInvoiceable()` is pure; `ensure()`/`pdf()` write an invoice number) | Only `isInvoiceable()` is called. No invoice endpoint in Phase 1. |
| Notifications | Mailables, `UltramsgWhatsappService`, `app/Services/Notifications/*`, queue jobs | Not changed. The API sends only the same registration/login OTP and password-reset mails the website sends. |
| Customer web auth | `CustomerAuthController`, `AuthOtpController`, `EmailOtpService`, `GuestOrderAccess`, session guard | Not changed. The API reuses `EmailOtpService` and `GuestOrderAccess::releaseFor()` unchanged. |
| Scanning | Admin scanner, `ScanLog` | Not changed. |

## 2. Current behaviour on `main`

### Authentication and OTP
- Customers are `User` rows **without** a staff role. Staff roles: `admin`, `event_manager`, `ticket_manager`, `support`, `scanner`, `super_admin`, `super admin` (`CheckoutIdentity::STAFF_ROLES`).
- Web login uses email/username and password (session). Registration is a two-step e-mail OTP (`request-otp` then `verify-otp`). There is also a passwordless login flow (`/auth/otp/send`, `/auth/otp/verify`).
- `EmailOtpService` binds each code to a key (the session id on the web). Verifying a login OTP calls `GuestOrderAccess::releaseFor($user)`, which releases orders placed as a guest with that e-mail.
- Password reset uses Laravel's broker.

### Events, ticket types, availability
- Event `status` values: `active` (upcoming, bookable), `sold_out` (`Event::ENDED`, shown as a previous event), `inactive` (hidden), `archived` (`Event::ARCHIVED`).
- Ticket types (`EventTicket`) have status `active` or `sold_out`. **There is no stock count**: availability is status-only. `currentPrice()` applies timed discounts (percentage or fixed, with start/end).
- Couple tickets have a maximum quantity of 2 (`CheckoutSelection::maxAllowedQuantity()`). `max_per_order` limits other types.
- Fees (`EventFee`) are percentage or fixed and are added at checkout. Since `2026_12_20` the charged fees are stored per order in `orders.fees_breakdown`. Older orders have no breakdown.
- Lineup (`EventLineup`), gallery (`EventImage`), house rules (newline text), map URL and venue map.

### Checkout and payment
- Web checkout: selection, buyer and attendee details (one holder per ticket), contact e-mail verification, optional promo code, server-side totals, then an order in `pending_payment` with `payment_link_token` and a payment timeout.
- `PaymentService::start()` returns a gateway URL. Settlement happens only server-side: the Paymob callback is verified with HMAC plus a transaction inquiry; the Fawaterak callback carries the order token and the server refreshes the invoice status; the Fawaterak JSON webhook is throttled.
- When an order becomes `paid`, `OrderObserver` issues tickets: `issued_tickets` (customer view) and `tickets` (scanner view).
- Orders that need booking approval wait for staff approval before payment.

### Buyer vs ticket holder
- The buyer is `orders.user_id` (or the guest `customer`); each `order_item` has holder name, e-mail and phone.
- `Order::scopeOwnedByCustomer` returns the user's orders, excluding `owner_unverified` ones, and includes legacy orders on the user's verified e-mail.
- `IssuedTicket::scopeOwnedByCustomer` returns tickets of the user's paid or partially refunded orders, **plus** tickets whose `holder_email` equals the user's verified e-mail (gifted tickets).

### Digital tickets and QR
- Ticket number and QR payload are `sprintf('%06d%03d%02d', orderId, itemId, seat)`. The QR payload **is** the ticket number.
- On `main`, customers get a PDF ticket (`/tickets/{uuid}/download`) and the website ticket page always shows the QR, unless the ticket is canceled or checked in (`CustomerPortal::qrVisible`).
- QR images are rendered by the third-party service `api.qrserver.com`, both on ticket pages and inside PDFs.

### Profile and My Orders
- `CustomerDashboardController`: profile, e-mail change with OTP, orders with tabs (all/paid/pending/failed/canceled/refunded), order detail, invoice PDF, tickets.
- Badges come from `CustomerPortal::orderBadge/paymentBadge/ticketBadge`.

### Apple Wallet, notifications, jobs
- Apple Wallet exists only on a pending branch (see §3). `main` has no wallet pass.
- E-mail and WhatsApp (Ultramsg) are sent for booking confirmation and tickets. There is no push-notification infrastructure.

## 3. `main` vs pending work

179 remote branches, 34 open PRs (most are old or superseded). The branches that change customer-facing ticket or payment behaviour:

| Branch | Status vs `main` | What it changes | Mobile impact |
|---|---|---|---|
| `claude/affectionate-albattani-lgsmnh` | Merged into `main`, then **reverted** on `main` (`4534162`) | Digital tickets (QR schedule, no PDF) | `main` is back to PDF tickets with an always-visible QR. The API's `qr.state` field already reserves `locked`/`scheduled` for when this returns. |
| `claude/gallant-turing-20aa3h` | 1 commit ahead | No PDFs; QR hidden until revealed, shown automatically from the day before the event; "View ticket" in e-mails | If merged, the API presenter must return `scheduled` + `available_at`. The Flutter app already renders those states. |
| `mosta/optimistic-archimedes-i7f8t6` | 1 commit ahead | Apple Wallet through the WalletWallet provider | A future `GET /me/tickets/{id}/wallet` can reuse it. Not exposed in Phase 1. |
| `claude/loving-cori-5hgpxe` | 11 commits ahead | Resend commands and guest list | None for Phase 1. |
| `claude/compassionate-ramanujan-l6daum` | 2 commits ahead (WIP) | Invoice PDF Arabic shaping | An invoice endpoint should wait for this to land. |
| `claude/happy-hawking-tov33g` | 1 commit ahead | Demo seeder | None. |

**Rule used:** the API reflects `main` only. Where pending work would change behaviour (QR schedule, wallet, invoices), the contract reserves fields but does not implement them.

## 4. Security findings (pre-existing, not introduced by Phase 1)

| # | Severity | Finding | Recommendation |
|---|---|---|---|
| S1 | **Critical** | The QR payload equals the ticket number, which is predictable (`order id`, `item id`, `seat`). Anyone who knows or guesses one ticket number can generate valid-looking QR codes for neighbouring tickets. | Introduce an unguessable QR token (random, or HMAC-signed) per ticket, accept both at the scanner during migration, and stop sharing the raw ticket number. Needs its own change with scanner tests. Not done in Phase 1, because it touches ticket issuance and scanning. |
| S2 | **Critical** | `GET /t/{ticketNumber}` has **no authentication**. It mints a 7-day signed URL for **any** ticket number and redirects to the PDF. Combined with S1, anyone can download other customers' tickets (holder name, QR). | Sign the `/t/` link at send time (WhatsApp) instead of signing on request, or require a per-ticket secret. Rate-limit meanwhile. |
| S3 | High | QR codes are rendered by the third-party `api.qrserver.com`. The ticket number (the QR payload) is sent to a third party, and tickets break if that service is down. | Render QR codes locally (for example `endroid/qr-code`, or SVG). The mobile app already draws QR codes on-device. |
| S4 | Medium | Laravel's default CORS config allows `*` on `api/*`. The API uses bearer tokens (no cookies, `supports_credentials=false`), so this is acceptable, but production should publish `config/cors.php` with an explicit origin list if any web client is added. | Review before go-live. |
| S5 | Info | Pre-existing test-suite failures on pristine `main`: 60 failures in 11 classes (express checkout, checkout wizard, frontend v2, and others). The website event page also leaves an output buffer open, which makes PHPUnit flag tests as risky. | Triage separately. Phase 1 adds 0 new failures (see `07-implementation-roadmap.md`). |

## 5. Environment isolation (verified before coding)
- `.env` was created locally from `.env.example`. It is not committed and contains no production credentials; payment keys are empty.
- Tests use the project's `phpunit.xml` (SQLite in memory) and fake mail.
- Screenshots used a throwaway SQLite file in a scratch directory, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync` and no gateway keys. The seed script refuses to run against any other database.
- No production URL was called for writes. The only production URL in the repo is the Flutter `config/production.json` base URL, used for builds only.
