# Fawaterk API v2 → v3 migration

Status: **implemented and mock-tested; NOT activated; real sandbox run still to do** (no sandbox credentials were available in the build environment).
Deadline: Fawaterk's own notice says *"API v2 will be deprecated on 1 Jan 2027"*. Live payment configuration is unchanged by this work: `FAWATERAK_API_VERSION` defaults to `v2`.

Source of truth for v3: the official OpenAPI 3.1 reference at <https://app.fawaterk.com/documentation> ("Fawaterak API 3.0.0"; servers `https://app.fawaterk.com` live, `https://staging.fawaterk.com` sandbox). The old v2 reference is <https://fawaterak-api.readme.io/reference/overview>.

## 1. Confirmed differences v2 → v3

| Area | v2 (current code) | v3 (documented) |
|---|---|---|
| Auth | `Authorization: Bearer <vendor API key>` | OAuth2 client credentials: `POST /oauth/token` `{grant_type, client_id, client_secret}` → Bearer access token (`expires_in` 31 536 000 s, optional refresh token). Created in dashboard → Integrations → OAuth client credentials |
| Base URL | `https://app.fawaterk.com/api/v2` | `https://app.fawaterk.com` + `/oauth/token`, `/api/v3/*` |
| Create payment | `POST /api/v2/invoiceInitPay` (needs numeric `payment_method_id`) | `POST /api/v3/createTransaction`. **Without** `payment_method_id` → hosted checkout (`data.url`, customer picks method). **With** it → direct payment (`data.payment_data`); `redirectOption: true` forces link mode |
| Payment identity | numeric `invoice_id` returned immediately | only `intent_key` (UUID) at creation; the numeric `transaction_id` exists only once the customer pays |
| Method ids | v2 `paymentId` list (`getPaymentmethods`) | `GET /api/v3/getTrPaymentmethods` → `payment_method_id` (only methods with "Integration status" enabled). **v2 ids are not guaranteed valid** |
| Inquiry | `GET /api/v2/getInvoiceData/{id}` | `POST /api/v3/getTransactionData {intent_key}` → `paid` (0/1), `transaction_id`, `total` (converted to EGP), `currency`, `status_text`, `pay_load`. Unknown intent → HTTP 422 |
| Paid webhook | `invoice_id`, `invoice_key`, `invoice_status`, `hashKey` over `InvoiceId/InvoiceKey/PaymentMethod` | `transaction_key` (=intent_key), `transaction_id`, `status` `paid`\|`pending`, `transactionHashKey` = HMAC-SHA256(`TransactionId=..&TransactionKey=..&PaymentMethod=..`, vendor API key) |
| Failed webhook | documented sample **unsigned** | **signed** `hashKey` (same string-to-sign). Configured only in the dashboard ("Failed webhook") |
| Cancel webhook | `referenceId` / `PaymentMethod` hash | same hash; adds `transactionKey`, `status` EXPIRED\|CANCELED. Dashboard-only URL |
| Refund webhook | **unsigned** | **signed**: HMAC over `transactionId=..&amount=..&currency=..`. Sent when a refund request is *approved*. Dashboard-only URL |
| Refunds | no API | `POST /api/v3/refund/{refundTypes,refundReasons,index,create,delete}`, `GET refund/details/{id}`; partial refunds, `refundable_amount ≥ 1`; `refund_type` 3 = integration transaction |
| Per-transaction webhook URL | not available | `redirectionUrls.webhookUrl` (path must contain `_json` for JSON bodies) |
| Redirect URLs | success / fail / pending | + `backUrl` |

**Not documented (so deliberately not assumed):** rate limits; idempotency keys / retry semantics; the set of `status_text` values (so no failure is ever inferred from it); whether `total` includes customer-borne commission; what a refund "approved" status code/state means for the money; Apple Pay (not mentioned anywhere in v3 — it is usable only if Fawaterk lists a `payment_method_id` for it); any way to look up a **v2 invoice through v3** (none documented) or whether v2 stays readable after 1 Jan 2027.

## 2. What changed in the code

| Component | Change |
|---|---|
| `app/Services/Fawaterak/FawaterakV3Client.php` (new) | Only documented v3 endpoints. Token cached encrypted (1 h); one fresh login on HTTP 401; 5 s connect / 20 s timeouts; reads retry on transport errors; **`createTransaction` and `refund/create` are never retried**; errors reduced to safe messages (no bodies, no secrets) |
| `FawaterakV3Credentials` (new) | Per-account client id/secret/API key/vendor key; API URL normalised to an `https://*.fawaterk.com` host — credentials can never be sent anywhere else |
| `FawaterakService` | `apiVersionForNewPayments()`, `createCheckoutDataV3()` (hosted checkout or validated method id; `pay_load` + `tr_number` carry our attempt reference; per-transaction `webhookUrl`), `v2Retired()` |
| `FawaterakGateway` | `initiate()` / `inquire()` dispatch by the **attempt's own** version. v3 "paid" requires `paid = 1` **and** `transaction_id > 0`, same intent, matching `pay_load.attempt`; never returns FAILED (unpaid ⇒ pending/unknown) |
| `payment_attempts.api_version` (migration `2026_12_11_000001`) | nullable; `NULL` ⇒ v2 (all history). Set once at initiation, **immutable** (model guard) |
| `PaymentService` | stores `api_version`; stores Fawaterk's numeric transaction id as `provider_order_id` on confirmation (needed for refunds); one-attempt-per-transaction check extended to it. Amount / currency / ownership / locking / ticket issuance logic is **unchanged** |
| `FawaterakWebhookController` | one endpoint for both generations (same URL as before); v3 attempts matched only by `intent_key` (or numeric id for refunds) **among v3 attempts**, v2 only among v2 — id spaces never cross; v3 signatures verified with vendor key or API key |
| `FawaterakRefundGateway` (new) + `RefundEventHandler` | API refunds for **v3 payments only**; v2 payments remain manual / external |
| `ConnectionTester`, `Definitions` | v3 account fields (`api_version`, `client_id`, `client_secret`); v3 connection test = token + method list (read-only) and warns about stored method ids that v3 does not list |
| Admin | `GET admin/payment-methods/fawaterak/v3-methods?account=ID` lists the merchant's v3 method ids server-side |
| Commands | `fawaterak:v2-outstanding [--settle]` (cut-over report), `fawaterak:health` (monitoring; scheduled every 15 min) |
| Untouched | Paymob, fake gateway, checkout UX, `PaymentController`, ticket issuance, order status rules |

## 3. Payment lifecycle (v3)

1. Checkout → `PaymentService::start()` (existing lock/reuse rules) → attempt created → `createTransaction` → `intent_key` stored as `transaction_id`, `api_version = 'v3'`, URL stored in `meta.url`; customer is redirected to the hosted page.
2. Customer returns to `front.fawaterak.callback` (**a hint only**) and/or Fawaterk POSTs `…/payments/fawaterak/webhook_json`. Both only trigger `getTransactionData` for *that* attempt's own merchant account.
3. `PaymentService::settle()` (unchanged) checks transaction binding, amount (attempt **and** order), currency, one-transaction-per-attempt, then — inside a DB transaction with row locks — marks the attempt/order paid and issues tickets exactly once.
4. `failed` / `cancel` / `pending` webhooks are stored and shown but never change money state; a paid attempt is never reverted by a late notification.
5. `orders:reconcile-payments` (every 2 min) re-checks open attempts (48 h window) with the version they were created with.

Method selection: stored `provider_card/wallet/apple_pay` id is used only if it appears in Fawaterk's `getTrPaymentmethods` for the merchant (cached 5 min); otherwise (or when blank) the hosted checkout is used and the customer chooses there. Checkout never fails on a stale v2 id.

## 4. Historical v2 compatibility and v2 retirement

* No data is migrated or rewritten. v2 attempts keep `api_version = NULL/'v2'`, their invoice ids, refunds and tickets; they are verified **only** through v2. A v3 call is never made for them (tested).
* Account switch/rollback is per *new* payment: flipping `api_version` on an account never moves an in-flight attempt (tested both directions).
* From 1 Jan 2027 (`FAWATERAK_V2_RETIREMENT_DATE`) new payments are forced to v3 regardless of settings. Existing v2 attempts are still checked best-effort (read-only; failure ⇒ stays pending, never paid).
* Whether v2 invoices remain readable after retirement is **not documented**. No v3 inquiry for v2 invoices is documented either, so none is implemented. **Procedure before the cut-off:**
  1. Activate v3 early (target ≥ 2 weeks before 1 Jan).
  2. Run `php artisan fawaterak:v2-outstanding` daily; at T-3 days run `--settle`. Open v2 attempts older than the 48 h reconcile window with money taken must be checked in the Fawaterk dashboard and recorded via the existing manual/external flows.
  3. After the cut-off any v2 attempt that was never settled stays "initiated" (never auto-paid); resolve it manually from the dashboard. Historical *paid* v2 attempts need no further calls.
  4. Ask Fawaterk support in writing whether v2 `getInvoiceData` stays available after 1 Jan 2027.

## 5. Merchant settings and credentials required (nothing is set by this change)

Per Fawaterak merchant account (Settings → Payments → Providers & Merchant Accounts): **API version** `v3`, **v3 OAuth client ID**, **v3 OAuth client secret**, API URL `https://staging.fawaterk.com` (sandbox) / `https://app.fawaterk.com` (live), and keep **API key** (used to verify v3 webhook signatures; the docs say "vendor API key") and optional **Vendor key** (either may sign). Method id fields (`provider_card`, `provider_wallet`, `provider_apple_pay`): use ids from the v3 list, or leave blank for hosted checkout. Legacy (no account) setups use `FAWATERAK_CLIENT_ID/SECRET/V3_URL/API_VERSION`.

Fawaterk dashboard → Integrations: **Failed webhook**, **Cancellation webhook**, **Refund webhook** → all `https://<site>/payments/fawaterak/webhook_json` (the endpoint serves v2 and v3). The paid webhook is sent per transaction (`webhookUrl`); keep the dashboard default Webhook URL pointing at the same endpoint while v2 invoices exist. These dashboard URLs are shared by v2 and v3, which is why one endpoint handles both.

## 6. Tests

`tests/Feature/FawaterakV3Test.php` — 41 tests / 261 assertions against a **mock** of the documented contract (`tests/Support/BuildsMerchantAccounts.php`): initialization, hosted checkout, card, wallet, Apple Pay (listed / unlisted id), paid confirmation, failed, canceled, pending, signature valid / invalid / missing / tampered / API-key-signed, duplicates and replays, out-of-order, aged-out attempts, timeouts (create, lookup), unexpected responses, wrong attempt / other merchant / unknown key, amount & currency mismatch, reconciliation, duplicate payment, ticket idempotency (tickets + mails once), refunds (acknowledgement ≠ success, idempotency, in-flight guard, signed approval evidence, completion flag, reject / timeout / <1 EGP, tickets cancelled only after confirmation, v2 stays manual), historical v2 + version binding + rollback + immutability + id-space isolation, credential errors, host restriction, retirement date, connection test, secret hygiene, token cache/refresh, v2 cut-over report, health command.

Full suite: 833 tests (793 before). The same **61 tests fail before and after** my change on a clean checkout (pre-existing, unrelated: checkout/event tests, e.g. HTTP 409 instead of 422); **0 new failures**. Paymob tests are unchanged and pass.

**Real sandbox verification: NOT performed** (no Fawaterk sandbox credentials available; no production calls were made). The mocked tests prove our handling, not Fawaterk's behaviour.

## 7. Remaining risks / things only the sandbox can answer

1. `total` vs customer-borne commission: if Fawaterk's `total` includes a commission, amount-mismatch will (safely) reject payments → verify with a card and a wallet payment.
2. `status_text` values and failed-payment behaviour in `getTransactionData` are undocumented → failures are learned only from the (signed) failed webhook; unpaid stays pending until the order expires.
3. Refund "approved" semantics: `FAWATERAK_V3_REFUND_APPROVAL_COMPLETES` stays **off**; staff confirm in the dashboard until a sandbox refund proves approval = money returned. The refund account also needs `refund_enabled_at` + `PAYMENTS_REFUNDS_LIVE`.
4. Confirm that per-transaction `webhookUrl` is honoured and that the dashboard Failed/Cancel/Refund URLs can be set.
5. Webhook signing key: docs say "vendor API key"; both stored keys are accepted. Confirm which one Fawaterk uses.
6. Apple Pay: undocumented in v3; enable only if it appears in `getTrPaymentmethods`.
7. No documented rate limits / idempotency: the duplicate-click protection is our own lock + attempt reuse.
8. `PAYMENTS_FAWATERAK_VERIFIED` still gates production (existing safeguard); v3 test = token + method list, no payment is created.
9. The repository contains **no mobile API or Flutter code**; the mobile app therefore goes through the same web checkout/callback pages, which are unchanged in behaviour. Re-test the Android/iOS deep-link return in the sandbox run.

## 8. Production activation checklist

- [ ] Deploy code + migration (additive; no behaviour change while `api_version` is `v2`).
- [ ] Create OAuth client in Fawaterk (sandbox first), store client id/secret on a **sandbox** account; run **connection test** (expects "Authenticated with Fawaterk v3").
- [ ] Set method ids from `admin/payment-methods/fawaterak/v3-methods` (or blank).
- [ ] Sandbox run with test cards (`5123450000000008` success, `5543474002249996` failure): hosted checkout, card, wallet, failed, pending, refund (partial) — record results; attest sandbox in the admin.
- [ ] Set dashboard Failed / Cancellation / Refund webhook URLs; confirm the paid webhook arrives at `webhook_json`.
- [ ] Production account: add client id/secret (keep existing API key), connection test, then set **API version = v3** on ONE account/low-traffic window; place a small real order; check order → paid → tickets → mail.
- [ ] Watch `php artisan fawaterak:health` (also scheduled) and admin payments review for 24 h; then switch the remaining accounts.
- [ ] Run `fawaterak:v2-outstanding --settle` daily until 1 Jan 2027; settle/resolve leftovers.

## 9. Rollback

Set the account's **API version** back to `v2` (or `FAWATERAK_API_VERSION=v2`). Effects: *new* payments use v2 again; every existing v3 attempt keeps being verified through v3 and its webhooks keep being accepted, so no in-flight or paid v3 payment is orphaned. Keep v3 credentials stored until all v3 attempts are final. After 1 Jan 2027 rollback to v2 is overridden by design (`v2Retired()`).

## 10. Monitoring

`php artisan fawaterak:health [--hours=24]` (scheduled every 15 min, logs `Fawaterk health alert:`; exit code 1): per-version attempts / paid / failed % / stuck open attempts / **paid orders without tickets**; rejected-signature and needs-review webhook counts. Also: admin → payments review queue (`needs_review` flags), `webhook_events` (`signature_status`, `processing_status`), `payments:sync`, and the existing `orders:retry-ticket-issuance`.
