# Test results (2026-12-11)

Everything below was **executed and observed**. Nothing was run against production.

## 1. Full Laravel suite: hotfix vs same-day pristine `main`

Same machine, PHP 8.3, SQLite in-memory (`phpunit.xml`), same composer lock apart from the added QR library. Each
worktree had its own `vendor/`.

| | Tests | Passed | Failed (failures + errors) | Skipped | Time |
|---|---|---|---|---|---|
| `main` `1eb09c8` | 793 | 714 | 60 | 19 | 114 s |
| hotfix `1fdb930` | 827 | 746 | 60 | 21 | 113 s |

- **New failures: 0. Fixed: 0.** The failing tests are the same 60, matched by class and test name.
- All 34 hotfix-only tests pass. The 2 extra skips are the MySQL-only race tests.
- No `main` test is missing from the hotfix run.
- Pre-existing failures by class (all checkout/frontend, unrelated to tickets):

  | Class | Failures |
  |---|---|
  | ExpressCheckoutTest | 25 |
  | ExpressCheckoutIdentityTest | 12 |
  | CheckoutWizardTest | 8 |
  | FrontendV2Test | 4 |
  | CheckoutBuyerValidationTest | 3 |
  | CheckoutPromoCodeTest | 2 |
  | CheckoutTicketRulesTest | 2 |
  | AdminNotificationsTest | 1 |
  | CompactTicketSelectorTest | 1 |
  | OrderAssignmentTest | 1 |
  | PaymentSecurityTest | 1 |
- Run time is unchanged (113 s vs 114 s).
- One existing assertion was changed on purpose. `RefundTicketIntegrationTest` used to expect `200` when looking up a
  staff-canceled ticket, which is the S6 bug itself. It now expects `409 {"code":"canceled"}`. Its real point, that an
  admin cancellation is not labelled a refund, is still asserted.

## 2. Security suites

| Suite | SQLite | MariaDB 10 (InnoDB) |
|---|---|---|
| `TicketAccessSecurityTest` (S2/S3/S1, 20 tests) | ✅ 20/20 | ✅ 20/20 |
| `TicketSecuritySwitchesTest` (2) | ✅ | ✅ |
| `ScannerAdmissionTest` (10) | ✅ | ✅ |
| `Mysql\ScannerConcurrencyMysqlTest` (2): 8 separate PHP processes admit one ticket at once | skipped (needs MySQL) | ✅ exactly 1 `admitted`, 7 `already_checked_in`; a staff-canceled ticket: 6/6 refused |
| Existing scanner-related suites (ScannerHardening, RefundTicketIntegration, RefundEndToEndJourney, EventLifecycle, …) | ✅ 120 passed | — |

**Mutation check:** with the staff-canceled rule removed from `TicketCheckIn`, 2 `ScannerAdmissionTest` tests fail.
The tests do detect S6.

Coverage of the requested cases:

| Case | Test |
|---|---|
| Owner access; other customer denied; anonymous denied; admin access | `test_s2_owner…`, `test_s2_anonymous…`, `test_s3_admin_ticket_page_and_pdf_render_locally` |
| Guest recovery (by ticket, by e-mail), only addresses on file, same answer for unknown, rate limits | `test_s2_recovery_*` |
| Expired, revoked, used-up and guessed grants; number instead of token | `test_s2_guessed_expired_revoked_and_used_up_grants_are_refused` |
| Grants die with refund, cancel and delete | `test_s2_grants_stop_working…` |
| No-store, no-referrer, no analytics or pixel, hashed token storage | `assertNoStore`, `test_s2_a_grant_downloads…stored_hashed`, legacy and invalid pages |
| Old links (`/t/`, signed public URL) never return a PDF | `test_s2_legacy_number_links_never_return_a_pdf` |
| Checkout confirmation, WhatsApp delivery, ticket mails | `test_s2_guest_checkout…`, `test_s2_whatsapp_uses_grants…`, `CustomerPortalTest` |
| Emergency switch; queued delivery option | `test_s2_emergency_switch…`, `test_s2_recovery_mail_can_use_the_queue…` |
| Local QR, no external request, decodes to the unchanged payload | `test_s3_*` (`Http::preventStrayRequests`, QR decoded back) |
| Secure payload: random, unique, no digits; historical tickets unchanged | `test_s1_secure_payloads…`, `TicketSecuritySwitchesTest` |
| Scanner: valid, duplicate, staff-canceled, refunded, canceled between lookup and check-in, stale second device, wrong event, unknown, malformed, legacy, secure, strict, role check, pinned library | `ScannerAdmissionTest` |
| True concurrent scans | `ScannerConcurrencyMysqlTest` (MariaDB) |
| Failed or canceled payment issues no tickets | `test_s1_failed_or_canceled_payment_issues_no_tickets` |

## 3. Browser: real scanner page with a camera feed

- **Set-up:** Chromium (Playwright) with a fake camera device that shows a synthetic QR code, against `php artisan
  serve` on this branch. SQLite file DB with synthetic data, mail to the log. Scanner user `scanner1` (scanner role,
  managing "Browser Night"). Screenshots are in `screenshots/`.
- The pinned library loaded from `/vendor/html5-qrcode/html5-qrcode-2.3.9.min.js` with SRI, and the camera started. No
  request went to unpkg.

| QR shown to the camera | Decoded in | Result | Screenshot |
|---|---|---|---|
| Legacy (number payload) | 64 ms | "Ticket Found" → Check In → "Ticket status updated successfully"; rescan → "Checked In", no button | `scanner-legacy.png` |
| Secure `TKH-…` | 41 ms | same as legacy | `scanner-secure.png` |
| Staff-canceled | 45 ms | "CANCELED — … Entry is not allowed", "Entry Denied", no button | `scanner-canceled.png` |
| Refunded | 82 ms | "REFUNDED / CANCELED … Entry is not allowed", no button | `scanner-refunded.png` |
| Ticket of another event | 62 ms | "Ticket not found…" | `scanner-wrong_event.png` |

Recovery flow in the browser:
- `/t/10000000001` → `200 text/html`, `no-store`, `no-referrer`, state "legacy" (`recovery-old-link.png`).
- "E-mail me this ticket" → "sent" (`recovery-sent.png`). One mail was written to the holder's address on file, sent
  after the response with no queue worker.
- The mailed `/tickets/download/…` link returned `200 application/pdf`, `no-store`, `no-referrer`.
- No Google Analytics or Meta Pixel request on these pages.

**Not tested:**
- physical phones;
- iOS Safari, Android Chrome and the real door devices;
- camera permission denial on a real device;
- torch;
- switching between two real cameras;
- poor light, cracked screens and printed or paper tickets.

These need the real devices (approval checklist).

## 4. Staging

**Not done.** No approved staging host exists. Nothing was deployed anywhere. Runbook §5 is the staging script.

## 5. Changed files (vs `main`)

See `git diff --stat origin/main...security/ticket-access-qr-scanner-hotfix`; the manifest is in `RELEASE_RUNBOOK.md` §1.
No file under `mobile/`, `routes/api.php`, `app/Http/Controllers/Api`, `app/Services/Mobile`, account deletion,
payments or checkout pricing is changed.

## 6. CI

`main` has no CI workflow. This branch adds `.github/workflows/ticket-security.yml`, with two jobs: the security and ticket regression suites on SQLite, and the race and scanner suites on a MariaDB 10.11 service. Run links are in the PR.
