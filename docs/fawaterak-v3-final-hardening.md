# Fawaterk v3 — Final hardening & safe activation

Status legend: **Implemented** (code) · **Mock-tested** (automated, mocked provider) · **Sandbox-verified** · **Approved** · **Activated**.
At the time of writing: everything below is *Implemented* and *Mock-tested*. **Sandbox-verified: BLOCKED** (no sandbox credentials / staging infrastructure were available). **Approved: no. Activated: no.** No live setting, credential or transaction was touched.

## 1. Version selection (`FawaterakService::newPaymentPolicy`)
Dates can only *remove* v2; they can never *add* v3.

| Configured | Before cut-off | At/after cut-off |
|---|---|---|
| v2 | v2 | **unavailable** (no switch to v3) |
| v3, credentials missing | unavailable | unavailable |
| v3, not approved | unavailable (never falls back to v2) | unavailable |
| v3, approved | v3 | v3 |
| kill switch `FAWATERAK_NEW_PAYMENTS_ENABLED=false` | unavailable | unavailable |

"Unavailable" = the Fawaterk method is not offered (`isConfigured` false) and `initiate()` throws a safe message; Paymob and other gateways are untouched. Existing attempts keep their own `api_version` for inquiry, webhooks and refunds. A failed v3 creation is never retried and never falls back to v2.
Exception: a **sandbox** account whose API URL is `https://staging.fawaterk.com` may create synthetic v3 payments before approval (that is how evidence is produced). A "sandbox" label on the live host gets no exemption.

**Cut-off:** Fawaterk's notice reads only "API v2 will be deprecated on 1 Jan 2027" (no time, no zone). We use **00:00 on 2027-01-01, Africa/Cairo (UTC+2) = 2026-12-31 22:00 UTC** (`FAWATERAK_V2_RETIREMENT_DATE`, `FAWATERAK_V2_RETIREMENT_TZ`). Tested at 23:59:59 / 00:00:00 Cairo and the UTC equivalents. *Provider confirmation of the exact instant is still an external input.*

## 2. Readiness ladder (`FawaterakV3Readiness`, stored in `config.v3_readiness`, no migration)
1 credentials (live) · 2 oauth + 3 methods (recorded by *Test connection*) · 4 webhook (recorded on the first **validly signed** v3 webhook; for production: dashboard URL confirmed + sandbox evidence account already got one) · 5 sandbox payment + 6 sandbox settlement/tickets (derived from the DB: a v3 attempt of the sandbox evidence account confirmed PAID by inquiry, order paid, tickets exist) · 7 refund (optional; refunds stay manual) · 8 explicit approval (typed `APPROVE V3` + reference, Settings → Payments → account panel).
Everything is bound to a fingerprint of host + client id + secret + signing key: changing any of them silently resets the ladder. A successful OAuth test is only rungs 2–3. Revoke is immediate. Legacy env-only setups need `FAWATERAK_V3_APPROVED=true`.

## 3. Webhook authentication — findings
Official spec (OpenAPI, app.fawaterk.com/documentation): every v3 webhook is `HMAC-SHA256(StringToSign, your_vendor_api_key)`, hex.
* paid/pending `transactionHashKey`: `TransactionId=&TransactionKey=&PaymentMethod=` · failed `hashKey`: same string · cancel `hashKey`: `referenceId=&PaymentMethod=` · refund `hashKey`: `transactionId=&amount=&currency=`.
* OAuth uses client id/secret (never a signing key). The spec does **not** say whether the "vendor API key" is the same value as the dashboard API key or the old v2 "vendor key". → Exactly **one** key is used: the account's `v3_webhook_key` if filled, else its API key. The v2 vendor key and client secret are refused. Which value is right is **requires provider confirmation + real sandbox webhook** (rung 4 proves it).
* Key is taken from the account that created the matched attempt (per merchant/environment). Constant-time compare. Missing/invalid/unverifiable v3 signatures → HTTP 403, nothing processed. A valid webhook is only a trigger: payment is decided by server-side `getTransactionData`.
* Not documented: replay protection (no timestamp). Replays are harmless because settlement is idempotent and inquiry-based.

## 4. Amounts and fees — findings
`getTransactionData` returns `total`, `commission`, `financial_breakdown{original_amount,fees,settlement_amount,…}`; `getTrPaymentmethods` returns `commission_on_customer`. The spec's own example is inconsistent (original 100 USD, total 100 EGP) and does **not** say whether `total` includes a customer-borne fee. Therefore: verification is unchanged and strict (`total` must equal attempt/order amount within 0.009, currency EGP); no tolerance added. A mismatch is never paid; the order log now records `provider_financials` for the operator. **Sandbox step required:** pay a card with `commission_on_customer > 0` and record `cartTotal` vs `total/original_amount/fees`. Only then may verification change, and only per documented semantics.

## 5. Refunds
Unchanged and conservative: API call acknowledgement = ACCEPTED; a signed approval webhook completes the refund only with `FAWATERAK_V3_REFUND_APPROVAL_COMPLETES=true` (default false). Fawaterk accounts cannot be marked refund-verified in the UI, so live API refunds stay disabled; manual confirmation remains. Meaning of "approved" is undocumented.

## 6. Historical v2
Never re-versioned or recreated. `php artisan fawaterak:v2-outstanding` lists open v2 attempts. The spec does not state whether `getInvoiceData` works after 1 Jan 2027: after retirement an unanswered inquiry stays *pending* (tested): nothing is paid, issued or cancelled. Manual procedure: from the Fawaterk dashboard export paid invoices, match `invoice_id` to the attempt, and settle only with that evidence. Do this **before** 31 Dec.

## 7. Dashboard configuration checklist
API URL (`https://staging.fawaterk.com` sandbox / `https://app.fawaterk.com` live) · OAuth client id + secret · API key · optional v3 webhook key · `v3_provider_*` method ids (v2 `provider_*` ids are never reused; blank = hosted checkout) · webhook URLs in the Fawaterk dashboard (paid `…/fawaterak/webhook_json`, failed, cancellation, refund) · API version = v3 · enable account. Secrets are encrypted, masked, never logged.

## 7b. Payment methods without a merchant account (Settings → Payment Methods → Edit)
Each Fawaterak payment method has a **Fawaterak v3 Payment Method** dropdown ("Load v3 methods" reads Fawaterk's v3 list with the server's `.env` credentials). Choose the method so the customer goes straight to card / wallet / Apple Pay, exactly like v2; blank = Fawaterk hosted checkout. If nothing is chosen yet and the v2 method id is in the v3 list, it is pre-selected as a suggestion (it only counts after Save). The v2 id is never sent to v3 on its own, and a stored id that is not enabled in v3 falls back to the hosted page instead of failing.

**Several Fawaterk accounts on the Payment Methods screen.** Each method also has **v3 Client ID / v3 Client Secret** (secret encrypted at rest, blank keeps it). v3 credentials of a method: its own client if filled (webhooks verified with that method's API key = Fawaterk's "HASH API key"); otherwise the server's `.env` client, but ONLY when the method's API key is blank or equal to `FAWATERAK_API_KEY`. A method of another account without its own client is **unavailable** for v3 (never charged to the server's account). Inquiry and webhook verification of an existing attempt use the credentials of the method that created it. Refunds for these methods stay manual.

## 8. Sandbox procedure (all steps BLOCKED until credentials exist)
Synthetic orders only, staging host, sandbox account: Test connection → hosted-checkout card payment (test card in spec) → verify paid webhook (rung 4), inquiry, order paid, tickets once → failed card, cancelled reference (Aman/Meeza), pending (Fawry) → replay each webhook → wallet if enabled → refund request + status check (record what "approved" means) → fee case above.

## 9. Cut-over
1. Provider confirms signing key, cut-off instant, fee semantics. 2. Sandbox ladder to rung 6. 3. Review `fawaterak:v2-outstanding`. 4. Create production account (live host), Test connection, confirm webhook URLs, *mark configured*. 5. Approve v3 with the sandbox evidence account. 6. Set API version v3, enable account (new payments switch). 7. Watch `fawaterak:health` (every 15 min), pending payments, 403 webhook events, tickets issued.
**Emergency:** Settings → account → *Disable* (or revoke v3 approval) or `FAWATERAK_NEW_PAYMENTS_ENABLED=false`: Fawaterk disappears for new payments, Paymob and existing attempts are unaffected. Never re-enable v2 after the cut-off.

## 10. Mobile
Keep all Fawaterk logic on Laravel. Deep links/browser returns never settle orders (they only trigger server verification). The Flutter app is not in this repository, so mobile hand-off is **not tested**.
