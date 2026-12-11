# 16 · Payments: integration audit, fake-gateway evidence and the sandbox plan (B2)

**Status: gateway sandbox verification BLOCKED.** No Paymob or Fawaterak sandbox credentials and no staging server exist. Everything below marked "verified" was verified with the built-in **fake gateway** or with **simulated HTTP responses** in tests. That proves our own logic: state machine, idempotency, binding, issuance. It does **not** prove the integration with Paymob or Fawaterak (their hosted pages, real callbacks, signatures as they really send them, sandbox amounts or currencies). No payment engine was rewritten in this work.

## 1. Audit of the existing integration

| Area | Paymob | Fawaterak | Evidence (tests) |
|---|---|---|---|
| Configuration | Per merchant account (`IntegrationAccount`, encrypted secrets) or `PAYMOB_*` env; `isConfigured` needs key + iframe/integration ids | Per account `api_key`, `vendor_key`, `provider_key`; `FAWATERAK_API_URL` (default `app.fawaterk.com`) | `PaymentConfigurationUiTest`, `PaymentSettingsUnifiedTest`, `PaymentAccountSwitchTest` |
| Environment guard | `PaymentEnvironment::assertLiveGatewaysAllowed` (off outside production unless `PAYMENTS_LIVE_GATEWAYS=true`) | `fawaterakAllowed()` | `PaymentEnvironmentTest` |
| Initiation | Server creates order + payment key, hosted checkout URL; our `merchant_order_id` = attempt reference | Server creates invoice; **refuses** to open without an invoice id (could never be verified) | `WebhookTrackingTest::test_new_attempts_carry_our_reference…` |
| Hosted checkout | Paymob page; the app opens it through a signed, single-use 10-minute hand-off; the payment-link token never leaves the server | Fawaterak page, same hand-off | `CheckoutApiTest::test_handoff_link_is_signed…` |
| Callback / webhook validation | HMAC (`PAYMOB_HMAC_SECRET`, per account); required in production (`PaymentEnvironment::paymobSignatureRequired`). Invalid → 403, never processed | `hashKey` HMAC with the vendor key for *paid* and *cancel*; *failed* and *refund* are unsigned by the provider's design → stored, no money effect | `PaymentSecurityTest` (6), `WebhookTrackingTest` (9) |
| What decides "paid" | Never the callback body: a server-to-server **inquiry** with the attempt's own account; the transaction must belong to our `merchant_order_id` | Invoice inquiry on the **stored** invoice id only (never a browser-supplied id); must be `paid=1` with `paid_at` | `CheckoutPaymobCallbackTest` (17) |
| Amount / currency | Inquiry amount must equal the attempt **and** the order total (±0.009); currency must equal the attempt's (`EGP`); unknown amount or currency is rejected | Same | `PaymentSecurityTest::test_anything_unknown_or_different_is_rejected` (data set), `…amount_must_match…` |
| Fees | Fees are part of the server-computed order total (quote = website pricing function); the gateway is charged the total | Same | `CheckoutApiTest::test_quote_uses_server_prices…fees`, `CheckoutParityTest` |
| Transitions | `pending_payment → paid` in one locked transaction; failed attempts keep the order payable; closed/canceled orders are never fulfilled automatically (flagged for refund review) | Same engine | `PaymentSettlementTest` (13) |
| Ticket issuance | After commit, once; failures retried by `orders:retry-ticket-issuance` without duplicates | Same | `PaymentSecurityTest::test_a_failure_while_issuing…`, `…retry_job…` |
| Duplicate callbacks / idempotency | Attempt row lock; `ALREADY_PAID` no-op; webhook dedupe key; one transaction id can settle one attempt ever (unique index) | Same | `PaymentSettlementTest::test_duplicate_callbacks…`, `PaymentSecurityTest::test_replaying…`, `…database_itself_refuses…` |
| Duplicate orders | Mobile `Idempotency-Key`; website draft/lock; double clicks reuse one gateway session | n/a | `CheckoutApiTest::test_idempotency_key…`, `PaymentSettlementTest::test_double_click…` |
| Expiry | `orders:expire-pending-payments` cancels unpaid orders after the configured timeout; a late payment reinstates only if still fulfillable, otherwise flagged for refund | Same | `PendingPaymentExpiryServiceTest`, `PaymentSecurityTest::test_a_late_payment…` |
| Pending recovery | `orders:reconcile-payments` re-inquires open attempts (2 min – 48 h) | Same; API errors leave the attempt pending | `PaymentSettlementTest::test_reconcile…`, `CheckoutPaymobCallbackTest::test_fawaterak_api_errors…` |
| Refunds | Refund module; live refund API **off** unless `PAYMENTS_REFUNDS_LIVE=true`; Paymob refund gateway exists | Refund webhooks stored; refunds handled manually ("approved" is not proof of money returned) | `RefundTest`, `FawaterakRefundTrackingTest`, `RefundEndToEndJourneyTest` |
| Credentials in the app | None. The app only calls our API (`payment-session`, `payment-status`); it cannot mark anything paid | — | `CheckoutApiTest::test_the_app_cannot_mark_an_order_paid`; repository grep of `mobile/` (no gateway names or keys) |

### Findings

| ID | Severity | Finding | Action |
|---|---|---|---|
| P1 | Medium | `PAYMOB_REQUIRE_HMAC` defaults to `false`. Production enforcement comes from `PaymentEnvironment::paymobSignatureRequired()`. Verify on the live server that the HMAC secret is set. Without it, every Paymob webhook is rejected in production (by design), and payments rely on browser returns and reconcile. | Owner: confirm the production HMAC secret is configured (read-only check in the admin integrations page). |
| P2 | Info | Fawaterak *failed* webhooks are unsigned by the provider. They are stored and never change money state. | None (documented). |
| P3 | Info | `PaymentSecurityTest::test_the_retry_job_finishes_issuance_when_no_callback_ever_repeats` fails on `main` too (date-dependent). | Pre-existing; tracked in the regression baseline. |

## 2. Fake-gateway lifecycle (verified locally, not a sandbox)

`CheckoutApiTest::test_payment_lifecycle_steps_1_to_15_never_duplicate_orders_or_tickets` runs the whole journey through the mobile API:

| Step | What happens | Asserted |
|---|---|---|
| 1 | Booking; repeated with the same idempotency key | One order |
| 2–3 | Pay → gateway reports failure | Order still payable, 0 tickets |
| 4 | Retry | New attempt; the old one is not reused |
| 5–6 | Pending (browser closed); reconcile runs | Still pending, 0 tickets |
| 7–8 | Gateway confirms; nobody returns to the app; reconcile recovers | Order paid |
| 9 | Tickets issued | Exactly 2 (one per seat) |
| 10–14 | 3× status polls, 3× reconcile, 3× issuance retry, simulator posts "paid" again | Still 1 order, 1 paid attempt, 2 tickets |
| 15 | App lists tickets; paying again | 2 tickets shown; `409 already_paid` |

The evidence command `payments:sandbox-report {order}` (staging only; refuses in production) agrees.

The Android and iOS real-API CI jobs run the same journey through the **real Flutter UI** against this commit's Laravel with the fake gateway (`tool/real_api`).

## 3. Official sandbox run (BLOCKED: inputs needed)

### Inputs the owner must supply

| Input | Paymob | Fawaterak |
|---|---|---|
| Sandbox / test account | Test-mode merchant (keys starting `egy_sk_test_` / `egy_pk_test_`), test integration ids (card, wallet) | Staging account on `staging.fawaterk.com`: API key, vendor key, provider key |
| Callback URLs registered at the provider | `https://<staging-host>/payments/paymob/callback` (processed + response) | `https://<staging-host>/payments/fawaterak/webhook_json` |
| HMAC / hash secret | Test HMAC secret | Vendor key |
| Test cards / wallets | From the Paymob test documentation | From the Fawaterak staging documentation |
| Staging server | Deployed and passing `deploy/staging/preflight.php` with `STAGING_PAYMENT_MODE=sandbox` | Same |

Credentials go **only** into the staging server's `.env` or the staging admin's integrations page. They never go into Git, CI logs, the app or this document. The preflight refuses non-test Paymob keys and a non-staging Fawaterak URL.

### Procedure (per gateway)

Set `PAYMENTS_LIVE_GATEWAYS=true`, `PAYMENTS_FAKE_ENABLED=false`, `STAGING_PAYMENT_MODE=sandbox`. Re-run the preflight. Then, with the staging app build and the synthetic QA user:

| # | Step | Expected | Evidence |
|---|---|---|---|
| 1 | Book 2 tickets in the app | One order `pending_payment` | `payments:sandbox-report` |
| 2 | Pay with a **successful** test card | Hosted page → back in the app → "paid" | App screenshot; report: 1 paid attempt |
| 3 | Callback arrives | Webhook `signature=valid`, processed | Report webhook table |
| 4 | Tickets | Exactly 2; shown in the app with QR | Report checks; app screenshot |
| 5 | New order: **declined** test card | Attempt failed, order payable | Report |
| 6 | Retry with a successful card | Paid, tickets once | Report |
| 7 | New order: close the hosted page (cancel) | Order stays payable; expires after the timeout | Report after `orders:expire-pending-payments` |
| 8 | Pending method (wallet/kiosk, if the sandbox offers one) | Pending, then paid by reconcile | Report after `orders:reconcile-payments` |
| 9 | Ask the provider dashboard to resend the callback (or replay it) | No new attempt, no new tickets | Report: deliveries > 1, tickets unchanged |
| 10 | Tamper with a callback (change the amount, wrong HMAC) | 403 / ignored, nothing paid | Report: `signature=invalid`, not processed |
| 11 | Refund (only if `PAYMENTS_REFUNDS_LIVE=true` on staging) | Refund recorded; refunded ticket refused by the scanner | Refund page; scanner test |

Record each result with date, build SHA and the report output in `FINAL_RELEASE_READINESS.md`. **Current state: not started, BLOCKED** on the inputs above.
