# 14 · Account deletion: requests, review, processing

Status: **built and tested on branch `claude/adoring-allen-ypn81a` (PR #176, draft). Not deployed.** `https://tkthouse.com/account/delete` is **not** publicly available until this branch is deployed and the URL is checked in a browser. No real request was processed and no production data was touched.

## 1. What a customer sees

| Step | Website (`/account/delete`, no sign-in, no app) | App (Profile → Delete account) |
|---|---|---|
| Verify | E-mail → 6-digit code (hashed, bound to the browser session, 10 min, 5 tries, single use, rate-limited by e-mail and IP, same answer for unknown and staff e-mails) | A valid signed-in session |
| Confirm | "I understand" checkbox | "I understand" checkbox (button disabled until ticked) |
| Result | "Received, **not deleted yet**", reference `DEL-000123` | Same message with the reference; the app signs out |
| Later | E-mail when deleted, on hold or closed | Signing in again shows "Deletion requested" (in review / on hold) instead of the delete button |

Both use `AccountDeletionService::request()` (one code path). Arabic: `/account/delete?lang=ar`, and the app sends its language; the customer e-mails follow it.

The page explains: a request is not immediate deletion; tickets for upcoming events, unpaid orders and refunds in progress are finished first ("We do not cancel tickets or refunds to delete an account"); what is deleted; what is kept and why; that the customer is e-mailed. **No timeframe is shown** unless `ACCOUNT_DELETION_PUBLIC_DAYS` is set (policy decision, §8).

## 2. Architecture

```
AccountDeletionPageController ─┐                      ┌─ AccountDeletionMail (queued, EN/AR, retries)
API AccountController ─────────┴─> AccountDeletionService ─┼─ AdminNotifier (bell)
                                         │                 └─ account_deletion_request_events (audit)
Admin AccountDeletionRequestController ─> AccountDeletionWorkflow ─> AccountDeletionAnalyzer (scope, blockers)
                                                                   └> AccountDeletionProcessor (+ PersonalDataRedactor)
account-deletions:remind (daily 09:15) ─> AdminNotifier::accountDeletionsOverdue
```

| Piece | File |
|---|---|
| Status enum `pending / in_review / completed / rejected` | `app/Enums/AccountDeletionStatus.php` |
| Request + events models | `app/Models/AccountDeletionRequest.php`, `AccountDeletionRequestEvent.php` |
| Migration (additive: new columns, new events table, two permissions) | `database/migrations/2026_12_30_000001_extend_account_deletion_requests.php` |
| Config (`handling_days`, `public_timeframe_days`, `mail_queue`) | `config/account_deletion.php` |
| Customer request, sign-out everywhere | `app/Services/Account/AccountDeletionService.php` |
| Staff workflow (locks, transitions, e-mails, audit) | `app/Services/Account/AccountDeletionWorkflow.php` |
| What the account touches; blockers | `app/Services/Account/AccountDeletionAnalyzer.php` |
| Erasure / anonymisation / redaction | `app/Services/Account/AccountDeletionProcessor.php`, `PersonalDataRedactor.php` |
| Admin screens | `resources/views/admin/account-deletions/{index,show}.blade.php` |
| E-mail | `app/Mail/AccountDeletionMail.php`, `resources/views/emails/account-deletion/message.blade.php`, `lang/{en,ar}/account_deletion.php` |
| Reminder | `app/Console/Commands/RemindAccountDeletions.php`, `routes/console.php` |

## 3. Admin procedure (Customers → Deletion requests)

Permissions: `account-deletions.view` (list, detail) and `account-deletions.process` (every action). The migration grants both to roles named admin / superadmin; the seeder lists them. Other roles get them through Roles.

1. **Start review.** Assigns the request to you (`in_review`). Nobody else can act on it at the same time; another admin must use **Take over** with a written reason.
2. **Check the detail page:** customer, verification method, account state, orders (paid), tickets, payments and refunds (no card data, tokens or codes), signed-in devices, the blockers, the data matrix, the history.
3. **Decide:**
   - **Complete**: tick the confirmation and type the reference. Refused while there are *blockers*: valid tickets for an event that has not ended (bought by the customer, or held by them on another order), orders awaiting payment/approval, refunds in flight.
   - **Cannot be completed yet** (hold): stays `in_review`; write the reason for the customer and an optional follow-up date (prefilled with the last event date). The customer is e-mailed exactly that text. Never cancel valid tickets or refunds to remove a blocker.
   - **Close without deletion** (rejected): only for a documented reason: customer withdrew; duplicate; not a customer account (staff accounts are closed by an administrator); legal obligation / dispute / chargeback / authority request; open fraud or security investigation. A written explanation (≥ 20 characters) is e-mailed with how to appeal or ask again. A new request can be made at any time.
4. **Notes** can be added while the request is open (internal, not e-mailed).

Every action writes an event (who, when, from → to, note, IP) and an `activity_log` entry (log name `account_deletion`). New requests raise a bell notification to staff with `view`; requests open longer than `ACCOUNT_DELETION_HANDLING_DAYS` (default 30, placeholder) raise one summary a day to staff with `process` (hold follow-up dates are respected). The sidebar shows the open count.

## 4. Processing: what is deleted, anonymised and kept

Completion runs in **one transaction** with the request row and the user row locked. If anything fails, everything rolls back, the request stays `in_review`, a `completion_failed` event is recorded and the admin sees an error. Repeating a completion does nothing. Data is written with query builder updates, so no order observers, ticket e-mails or activity entries run.

| Data | Where | Action | Why |
|---|---|---|---|
| Name, username, e-mail, phone, password, profile photo, last login IP, affiliate code | `users` | anonymise (`Deleted customer`, `deleted-<id>-<random>@deleted.invalid`, random password, `is_active = false`) | Orders reference the row; it can never sign in again |
| App tokens, push devices, notification settings, push log, checkout idempotency keys | `personal_access_tokens`, `mobile_*` | delete | Only needed while the account exists |
| Web sessions, remember-me, password reset links, the user's bell notifications, roles | `sessions`, `users.remember_token`, `password_reset_tokens`, `notifications`, `model_has_*` | delete | Signs out everywhere; blocks recovery |
| Buyer name, e-mail, phone, address | `customers` (matched by the account's e-mails) | anonymise | Orders keep the buyer link without contact details |
| Ticket holder name, e-mail, phone, gender, social profile | `order_items`, `tickets`, `issued_tickets` (own orders, and the customer as holder on other orders; other holders untouched) | anonymise | Only after the events are over (blockers) |
| Order numbers, amounts, fees, statuses, dates, invoice numbers and snapshots | `orders` | **retain** | Tax and accounting |
| Payment attempts, gateway references, refunds, webhooks, imported transactions, routing snapshots | `payment_attempts`, `payment_refunds`, `webhook_events`, `external_transactions`, `checkout_routings` | **retain, redacted** (known names/e-mails/phones replaced with `[deleted]` in text and JSON; amounts and references untouched) | Reconciliation, refunds, disputes |
| Ticket numbers, check-ins, scan history | `tickets`, `issued_tickets`, `scan_logs` | retain, redacted | Door and fraud records |
| Activity log, staff notifications about the orders, assignment notes | `activity_log`, `notifications`, `order_assignments` | retain, redacted | Staff accountability |
| The request and its history | `account_deletion_requests`, `…_events` | retain, minimised (masked e-mail + SHA-256 hash; reason and notes redacted) | Proof the request was handled |
| Profile photo file | public disk | deleted after commit | |

Not touched: other customers, other holders, financial amounts, valid tickets, refunds, QR/scanner behaviour, checkout, payment callbacks and webhooks.

**Known limits** (documented, not hidden): free text written by staff in other places (e.g. an order note naming the customer) is only redacted where it contains a known identifier; data in backups and in third-party systems (payment gateways, e-mail provider logs) is outside this process and follows those systems' retention; the `customers` table is shared by e-mail, so a guest order placed with the same e-mail is anonymised too (intended).

## 5. Access during and after

- **On a verified request:** app tokens deleted, push devices invalidated, web sessions (database driver) deleted, remember-me rotated. Push is suppressed for open requests and inactive accounts (`SendCustomerPush::mayNotify`).
- **Frozen account while the request is open** (one rule, `App\Services\Account\AccountFreeze`, called by the shared services *and* each entry point, so no route can skip it; refused calls throw `AccountFrozenException`, rendered as `409 {code: deletion_pending}` for the API and website AJAX, and as a form error otherwise):

  | Action | While open | Where enforced |
  |---|---|---|
  | Sign in (password, e-mail code, app) | **Allowed**, read-only | — (needed to see paid tickets) |
  | View orders, tickets, ticket PDFs, invoices, request status | **Allowed** | — |
  | Pay an order that already exists | **Allowed** (decision: the money is owed for an order placed before the request; staff see it as a blocker) | — |
  | Remove a push device | **Allowed** (reduces exposure) | — |
  | Contact support / refunds | **Allowed** (website contact page, `mailto`) | — |
  | Place a new order (website or app) | Blocked | `OrderPlacementService::place` (both channels) |
  | Change name/phone/photo | Blocked | web `updateProfile`, API `PATCH /me` |
  | Change e-mail (incl. post-checkout e-mail correction) | Blocked | `EmailChangeService::request/confirm`, web + API controllers, `CheckoutController::changeEmail` |
  | Set a password / reset it with a reset link | Blocked (e-mail-code sign-in still works) | `AccountPasswordController::store`, API `POST /me/password`, `ResetPasswordController::resetPassword` |
  | Register a push device / change notification preferences | Blocked | `DeviceController::store/updatePreferences` |

  Rejecting the request (e.g. `customer_withdrew`) lifts the freeze at once. A dedicated status-only login was considered and not built: the account stays signed-in-capable but read-only, which keeps ticket access and adds no second auth mechanism. Status can be checked in the app (Profile → deletion card), or on `/account/delete` by proving the mailbox again: a repeat shows the open request's state (waiting, in review, on hold) instead of "received". Tests: `tests/Feature/AccountFreezeTest.php`.
- **On completion:** the account is inactive with an unknown e-mail and random password, so every login path refuses it (`is_active` checks in web, OTP and API logins and `EnsureUserIsActive`); tokens are gone, so the API returns 401 and no data.
- **Repeats:** one open request per account (row lock on the user); repeats are recorded as `resubmitted`, return the same request (API 200) and send nothing. After completion or rejection a new request is a new row.

## 6. Customer e-mails

`AccountDeletionMail`, queued (`ACCOUNT_DELETION_MAIL_QUEUE`, default `default`), `afterCommit`, 5 tries with back-off, branded layout, EN/AR. Holds only the reference, dates and staff-written text; no links with tokens.

| Kind | When | Promise |
|---|---|---|
| received | Request created (not on repeats) | "This is a request: your account has not been deleted yet" |
| on_hold | Admin puts it on hold | The reason and follow-up date; deletion follows later |
| rejected | Closed for a documented reason | The explanation, how to appeal or ask again |
| completed | **Only after** the processing transaction committed | Sent to the original address, captured before anonymisation. States that it covers live systems only, not backups or payment providers' own records |

A queueing failure does not undo the decision: it is logged and shown in the history (`customer_email_failed`). Each sent e-mail is recorded (`customer_emailed`).

## 7. Security tests

`tests/Feature/AccountDeletionWorkflowTest.php` (15), `AccountDeletionPageTest.php` (9), `AccountFreezeTest.php` (7), `Api/V1/AccountApiTest.php` (deletion case). Covered: guests, customers and staff without the permission get 403 on every page and action; view-only staff cannot act; actions are POST-only in the `web` (CSRF) group with the `process` permission; IDOR on the status endpoint; a second admin cannot start/complete/reject someone else's review; explicit take-over; concurrent and repeated completion run once and e-mail once; wrong confirmation and missing acknowledgement change nothing; a failure mid-processing rolls back everything; blockers keep tickets valid; rejection needs a documented code and explanation; financial records and gateway references kept while PII is removed; holder anonymisation does not touch other holders or the buyer; one reminder a day; push suppressed; account frozen on every web/API entry point (profile, e-mail, password set and reset, new orders, devices, preferences) and unfrozen on rejection; mutation check: removing the order guard makes 2 tests fail; OTP expiry/replay/session binding/enumeration and rate limits (page test). Mutation checks: removing the blocker check or the reviewer check makes a test fail.

OTP codes and the e-mail on completed requests are stored only hashed. Deletion pages carry no tokens in URLs, so nothing sensitive can reach analytics.

## 8. Decisions needed before production

1. **Handling period** for overdue reminders (`ACCOUNT_DELETION_HANDLING_DAYS`, placeholder 30).
2. **Public timeframe**, if any (`ACCOUNT_DELETION_PUBLIC_DAYS`; unset = no promise on the page or in e-mails).
3. **Retention periods** for orders/invoices under Egyptian tax law, and whether invoices must keep the buyer's name (today the buyer link is anonymised; `invoice_snapshot` holds no buyer PII).
4. Confirm the frozen-account policy above (especially: paying an existing unpaid order stays allowed). It changes live website behaviour only for accounts with an open request and needs the same approval as the rest of this feature.
5. Who processes requests (assign the two permissions) and the support contact used in e-mails (`contact_email` setting).
6. Legal review of the page and e-mail texts (EN and AR).

## 9. Screenshots (local, isolated SQLite, synthetic data)

`screenshots/account-deletion/`: `admin-1-list.png` (list, KPIs, overdue), `admin-2-on-hold.png` (upcoming-ticket blocker, hold), `admin-3-in-review.png`, `admin-4-completed.png`, `admin-5-rejected.png`, `admin-6-pending-overdue.png`; public page `deletion-1-email.png`, `deletion-2-code.png`, `deletion-3-done.png`, `deletion-4-arabic.png`, `deletion-5-mobile.png`.

## 10. Deployment (staging first, with explicit approval)

1. Deploy the branch to **staging** with synthetic data only. Run `php artisan migrate` (additive: columns, one table, two permissions; `down()` provided). No seeder needed (the migration grants admin roles).
2. A queue worker must run (`QUEUE_CONNECTION=database` → `php artisan queue:work`), and the scheduler (`schedule:run` every minute) for reminders.
3. Set the config values from §8. Check `contact_email`.
4. On staging: make a request from the page and from the app, see the bell notification, start review, hold, complete with a past-event test account; check the e-mails in the staging mailbox; check the account can no longer sign in.
5. Only then, with approval, production. Then open `https://tkthouse.com/account/delete` in a browser and only then enter it in Google Play's Data safety form.

**Google Play:** needs the web URL (above, after deployment) and in-app deletion (Profile). **App Store (5.1.1(v)):** in-app deletion initiation is present; Apple accepts a review step and asks that the timeframe be explained, which the page and e-mails do without inventing one (decide §8.2 to give a concrete one).
