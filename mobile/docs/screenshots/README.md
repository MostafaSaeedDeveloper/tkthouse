# Screenshots

**What these are:** a Flutter **web** build (release mode) running in headless Chromium against a local Laravel server. The server used a throwaway SQLite database with synthetic data, mail written to the log, and the built-in **fake payment gateway**. They show the real app UI and real API responses.

**What these are not:** Android emulator, iOS simulator or device captures. Phase 2 has **not** been device-tested (see `../../README.md` and `docs/mobile/09-security-production-readiness.md`). No real customer, order, payment or gateway account was involved.

## Phase 1
`02`–`32`: home, events, event details, sign-in, registration, account, orders, tickets and QR, Arabic RTL, small and large phones.

## Phase 2: booking, checkout and payment

| File | Shows |
|---|---|
| `40-checkout-tickets.png` | Step 1: ticket selection (couple tickets step by 2, sold-out disabled). The total comes from `POST /checkout/quote`. |
| `41-checkout-guest-buyer.png` | Step 2: guest buyer, with no account or password |
| `42-checkout-verify-email.png` | E-mail code (masked address, resend cooldown) |
| `43-checkout-attendees.png` | Step 3: one card per ticket holder, "Same as buyer", gender, social profile |
| `44-checkout-review.png` | Step 4: review with the promo code applied |
| `45-checkout-review-total.png` | Server breakdown (subtotal, discount, fee on the undiscounted subtotal, total), payment method, Pay |
| `46-payment-in-browser.png` | App while the hosted page is open in the browser tab |
| `47-hosted-payment-page-website.png` | The **website's** existing payment page, reached through the single-use `/app/pay` hand-off. Here it is the fake gateway, not Paymob or Fawaterak. |
| `48-payment-confirmed.png` | Back in the app: the server-verified paid state, order summary, tickets ready |
| `50-checkout-signed-in-buyer.png` | Signed-in customer: buyer prefilled from the account; no code needed (the server requires the account e-mail) |
| `51-payment-failed.png` | Failed attempt: try again or switch method |
| `52-home-complete-payment-banner.png` | Unpaid order resume banner on Home |
| `60-ar-checkout-tickets.png`, `61-ar-checkout-guest-buyer.png` | Arabic, right to left |
| `62-small-checkout-tickets.png` | 320 × 568 phone |
