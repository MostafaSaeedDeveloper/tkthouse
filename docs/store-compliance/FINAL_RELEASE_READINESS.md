# TKT House app: final release readiness (authoritative)

**Date of this audit:** 2026-12-10. Updated 2026-12-15 after "Mobile application finalization, integration, QA and release readiness" (gap analysis: `docs/mobile/18-finalization-gap-analysis.md`).

**Branch:** `claude/adoring-allen-ypn81a`. **PR:** 176 (Draft). **`main`:** `1ce4cb7` (Fawaterk API v3), merged into this branch; `main` itself is not changed by this PR. **Production:** untouched: nothing deployed, no flag enabled, no live QR or scanner change, no real customer data, no real messages, no store submission.

This file is the single place for the launch verdict and the launch blockers. Detail lives in these docs:

| Topic | Doc |
|---|---|
| Ticket/QR security S1–S3, rollout and rollback | `docs/mobile/12-security-findings.md` |
| Payments audit, fake-gateway lifecycle, sandbox plan | `docs/mobile/16-payments-sandbox.md` |
| Staging package, preflight, runbook | `deploy/staging/RUNBOOK.md`, `docs/mobile/10` |
| Account deletion; its website release package | `docs/mobile/14`, `docs/store-compliance/ACCOUNT_DELETION_RELEASE_PACKAGE.md` |
| Privacy, deletion, terms, refunds, support drafts (EN/AR); "TicketEasy" | `docs/legal-drafts/` |
| Store setup, signing, TestFlight | `docs/mobile/13` |
| Native staff scanner (two-step lookup → Check in) | `docs/mobile/17-staff-scanner.md` |
| Finalization gap analysis | `docs/mobile/18-finalization-gap-analysis.md` |

**Evidence rules used throughout:**

- "Passed" means executed, with the result observed.
- A fake-gateway test is never reported as a Paymob or Fawaterak sandbox test.
- Each status column is separate. Code complete ≠ locally verified ≠ CI verified ≠ staging verified ≠ production deployed ≠ store verified.

---

## 1. Verdicts

| Platform | Verdict | Why (short) |
|---|---|---|
| **Android (Google Play)** | **NOT READY: BLOCKERS REMAIN** | The developer work for B1–B3 is done and verified locally and in CI. The blockers are no longer missing code. What remains needs external action: the website release with S2/S3 and the deletion page must be **approved and deployed** (B1, B3); a **staging host and sandbox credentials** must exist so payments can be verified (B2); the policies must be legally approved and published (L2–L4); and the signing and console inputs must be supplied (L5–L8). |
| **iOS (App Store)** | **NOT READY: BLOCKERS REMAIN** | Same server-side items. In addition, there is no signed IPA or TestFlight build (no Apple credentials), and App Review needs a reviewer account on an approved, live backend. |

Each of these blockers needs an owner decision, credentials, a host or an approval. None is a missing code change. Once they are done, and the staging and sandbox runs pass, both platforms move to **READY EXCEPT FOR EXTERNAL DEPENDENCIES** (signing, console forms, listings, physical-device test), and then to READY.

## 2. Status per area (separate columns)

Legend: ✅ done and observed · ⚪ not done · ⛔ blocked on an external input · n/a.

| Area | Code complete | Locally verified | CI verified | Staging verified | Production deployed | Store verified |
|---|---|---|---|---|---|---|
| S2 ticket download grants and recovery flow | ✅ | ✅ `TicketAccessSecurityTest` (S2: 13 tests) | ✅ (Laravel regression job) | ⛔ no staging | ⚪ needs approval | n/a |
| S3 local QR rendering everywhere | ✅ | ✅ (S3: 3 tests, incl. decoding the image to the same payload) | ✅ | ⛔ | ⚪ needs approval | n/a |
| S1 secure payloads and strict scanner (switches **off**) | ✅ | ✅ (S1: 3 tests + `TicketSecuritySwitchesTest` 2) | ✅ | ⛔ (real scanner device) | ⚪ switches off; needs approval | n/a |
| Staging package and strict preflight | ✅ | ✅ `StagingPreflightTest` 9; package built | ✅ | ⛔ no host | n/a | n/a |
| Flutter staging config (no production fallback) | ✅ | ✅ Flutter unit test; `build_android.sh staging` refuses production | ✅ analyze/test job | ⛔ staging APK/ZIP needs `STAGING_API_BASE_URL` | n/a | n/a |
| Payments: logic (fake gateway, steps 1–15) | ✅ (engine unchanged) | ✅ lifecycle test + 100+ payment tests | ✅ | ⛔ | live today (unchanged) | n/a |
| Payments: Paymob/Fawaterak **sandbox** | n/a | **⛔ not run** | ⛔ | ⛔ no credentials | — | — |
| Payments: app orders through a Fawaterk **v3** merchant (mock of the documented contract) | ✅ (website `PaymentService`; no app change) | ✅ `MobileFawaterakV3Test` 2 | ✅ (Laravel regression job) | ⛔ | v3 live on the website per `main` | n/a |
| Native staff scanner (two-step, like the website; switch **off**) | ✅ | ✅ `StaffScannerApiTest` 11 (SQLite + MariaDB), Flutter 25 | ✅ emulator (live CameraX preview) + simulator (no camera → manual) | ⛔ | ⚪ `MOBILE_STAFF_SCANNER_ENABLED=false` | ⚪ |
| Account deletion (app, web page, admin, freeze) | ✅ | ✅ 38 tests | ✅ | ⛔ | ⚪ **`/account/delete` NOT live** | ⚪ |
| Privacy / deletion / terms / refund / support texts | ✅ drafts EN+AR | n/a | n/a | n/a | ⚪ needs legal approval | ⚪ |
| Android app | ✅ | ✅ analyze, 93 tests, release APK checks | ✅ build, emulator tour, real-API journey | ⛔ | n/a | ⚪ not submitted |
| iOS app | ✅ | n/a (no macOS here) | ✅ simulator build, tour, real-API journey, release compile | ⛔ | n/a | ⚪ no signed build |

## 3. Launch blockers

### 3a. Developer / technical

| ID | Description | Severity | Platform | Owner | Action | Verification | State |
|---|---|---|---|---|---|---|---|
| **B1** | Live ticket security. **S2:** any ticket's PDF and QR could be downloaded by number. **S3:** QR payloads were sent to a third party. **S1:** the QR payload is guessable. | Critical | Website (both apps) | Developer ✅ → owner approval → deploy | S2: random hashed expiring revocable grants; old links open a recovery page that e-mails the addresses on file; no-store/no-referrer; no trackers on those pages. S3: all QR codes drawn locally; the external renderer was removed. S1: uniqueness check; switches stay **off**. Rollout and rollback in doc 12 §1.4–1.5. | `TicketAccessSecurityTest` 19/19, `TicketSecuritySwitchesTest` 2/2 (local and CI); staging: real scanner with an old and a new ticket | **Code complete, locally and CI verified. Not deployed (needs approval).** |
| **B2** | No staging host; no gateway sandbox run | Critical | Both | Owner (host, DNS/TLS, sandbox keys) → developer (run) | Package, strict preflight, runbook, staging app builds and the sandbox procedure are ready (`deploy/staging`, doc 16 §3) | Preflight passes on the host; sandbox steps 1–11 recorded with `payments:sandbox-report` | **BLOCKED: no approved staging server, no sandbox credentials** |
| **B3** | Account deletion not live; policies not approved | Critical for both stores | Both | Owner + counsel → developer deploy | Release package with migrations, queue, scheduler, env, verification and rollback (`ACCOUNT_DELETION_RELEASE_PACKAGE.md`). Legal drafts EN/AR (`docs/legal-drafts`). Enter the URL in Play only after it is verified live. | `GET /account/delete` (EN/AR) 200 live; one synthetic request end-to-end | **Code complete; NOT deployed; drafts awaiting legal review** |
| B4 | Push has never reached a device (no Firebase/APNs) | Medium (optional at launch) | Both | Owner → developer | As in doc 12 §3 | Received notification | Open |
| B5 | No physical-device test | High | Both | Owner (devices) + developer | Staging build on 1 Android phone and 1 iPhone; scan with the real scanner | Screenshots + scan log | Open (needs staging) |
| B6 | `.well-known` (App/Universal Links) not deployed | Low | Both | Developer + owner | Templates in `docs/mobile/well-known/` | `pm verify-app-links` | Open (optional) |
| B7 | iOS `aps-environment` = development | Low | iOS | Developer at signing | Check the exported IPA | `codesign -d --entitlements` | Open (at signing) |
| B8 | Scanner page loaded `html5-qrcode` from unpkg, unpinned and without SRI (S3b) | Medium | Website scanner | Developer + owner approval | Pinned local copy 2.3.9 with `integrity=` (hotfix PR #178, also in this branch) | Real scanner device | **Code complete; not deployed (needs approval)** |
| B9 | Staff could check in a ticket that staff (not a refund) canceled (S6) | Low | Website scanner | Developer | Refused by the shared `TicketCheckIn` engine (hotfix PR #178, also in this branch) | `ScannerAdmissionTest` | **Code complete; not deployed (needs approval)** |
| B10 | Legacy tickets (issued before `TICKET_SECURE_QR_PAYLOAD`) stay guessable for admission until their events end | High (residual) | Website | Owner | Turn on S1 step 1 as early as approved; strict mode after old events | Doc 12 §1.3 | Open (rollout) |
| — | ~~iOS demo-tour flake~~, ~~frozen-account gaps~~, ~~no privacy manifest~~ | — | — | — | Fixed in this PR | Previous round | Fixed (not deployed) |

### 3b. Business / legal decisions (not developer tasks)

| ID | Decision needed | Who | Blocks |
|---|---|---|---|
| L1 | Approve the website release (S2/S3 + deletion page) and its date; plan the S1 switches with the scanner team | Owner + operations | B1, B3 |
| L2 | Privacy policy: entity, controller, retention, legal bases, cookie consent for Google Analytics and Meta Pixel, Arabic version (`docs/legal-drafts/01`) | Owner + counsel | Both stores |
| L3 | **"TicketEasy" on the Terms page:** it came with the first import of the code; no other trace. The proposed correction is in `docs/legal-drafts/03` and `06`. Also: the "10% non-refundable fee" clause does not match the system (fees are set per event). | Owner + counsel | Store review |
| L4 | Deletion policy values: handling days, public timeframe, retention, rejection reasons (`docs/legal-drafts/02`) | Owner + counsel | B3 |
| L5 | Reviewer access without a real card (approval event, free event, or stop at the payment page) | Owner | Both |
| L6 | Content / age rating | Owner | Both |
| L7 | Listings, production screenshots, support URL (`docs/legal-drafts/05`) | Owner | Both |
| L8 | Developer accounts, upload key / Play App Signing, Apple certificates and profiles, ASC API key | Owner | Both |
| L9 | Staging: host, domain, DNS/TLS, separate DB/Redis/storage; Paymob test account and Fawaterak staging account | Owner | B2 |

## 4. Google Play

Requirements were checked on 2026-12-10 against official Google pages.

**Passed (verified in this repo/build):**

| Requirement | Evidence |
|---|---|
| Target API level 36 (required since 31 Aug 2026) | `aapt2 dump badging` of the release APK: `targetSdkVersion:'36'`, compileSdk 36 |
| 64-bit | `native-code: 'arm64-v8a' 'armeabi-v7a' 'x86_64'` |
| **16 KB page size** (updates must support it from **1 Feb 2027**, [developer.android.com](https://developer.android.com/guide/practices/page-sizes)) | Every `lib/arm64-v8a/*.so` and `lib/x86_64/*.so` has LOAD alignment ≥ 16384 (`libflutter.so`/`libapp.so` 65536). `zipalign -c -P 16 -v 4` → "Verification successful". |
| Permissions minimal | INTERNET, POST_NOTIFICATIONS, **CAMERA** (only for the staff ticket scanner; asked at first use; `uses-feature camera required=false`, so the app installs on devices without a camera), plus WAKE_LOCK, ACCESS_NETWORK_STATE and C2DM RECEIVE from Firebase Messaging. No location, contacts or storage. Camera frames are decoded on the device and never stored or uploaded; only the decoded ticket code is sent to TKT House. |
| Account deletion in the app **and** via a web link | Profile → Delete account; `/account/delete` (built; **not live**, B3) |
| **Payments policy: Play Billing not required** | [Play Payments policy](https://support.google.com/googleplay/android-developer/answer/9858738): "Google Play's billing system must not be used in cases where … payment is primarily … for the purchase of physical services (such as … tickets for live events)". The app sells tickets to physical live events. It has no digital goods, subscriptions or tips. **Do not add Play Billing.** |
| AAB build path | `flutter build appbundle --flavor prod` (CI path); **unsigned** until the upload key exists |
| Demo separated from production | Separate application id `com.tkthouse.app.demo`, "DEMO" ribbon, offline backend, QR payloads `DEMO-…` that cannot match a real ticket, no network payments |

**Remaining (inputs required):** upload key and Play App Signing (L8); store listing (L7); content rating (L6); app access for reviewers (L5); Data safety form (below); privacy policy URL (L2/B3).

**Data safety form draft** (fill in only after L2 is settled):

| Question | Answer |
|---|---|
| Does the app collect or share user data? | Collects: yes |
| Encrypted in transit? | Yes (HTTPS only) |
| Can users request deletion? | Yes. In app, and at `https://tkthouse.com/account/delete` (once live) |
| Personal info → Name, Email, Phone, User IDs | Collected; required; App functionality, Account management |
| Personal info → Other info (attendee gender, social profile) | Collected; optional per event; App functionality |
| Financial info → Purchase history | Collected; App functionality |
| Financial info → Payment info | **Not collected by the app.** Card data is entered on the gateway's page. Confirm with counsel how the gateway hand-off should be declared. |
| Device or other IDs | Collected (FCM installation/registration token) if notifications are enabled; App functionality |
| Photos and videos | **Not collected.** The camera (staff scanner only) is processed on the device; no image leaves the phone |
| Shared | Payment providers receive buyer details during payment (on the website page). Firebase acts as a service provider. Counsel to confirm "shared" vs "service provider" treatment. |

**Store listing draft (owner to edit):**

- Title: "TKT House".
- Short description:
  - EN: "Book tickets to TKT House events and keep them on your phone."
  - AR: "احجز تذاكر فعاليات TKT House واحتفظ بها على هاتفك."
- Full description: the same points as the website's about page, plus: book in a few steps, pay securely on the payment provider's page, QR tickets and PDF, order history and invoices, booking notifications, account deletion, and a ticket scanner for authorised event staff (sign-in with a staff account).

## 5. Apple App Store

**Passed:**

| Requirement | Evidence |
|---|---|
| Xcode 26 / iOS 26 SDK (required since 28 Apr 2026) | CI uses Xcode 26.6 (`MD_APPLE_SDK_ROOT=/Applications/Xcode_26.6.app`); simulator and release compiles succeed |
| Deployment target iOS 15.0; iPhone + iPad | `IPHONEOS_DEPLOYMENT_TARGET = 15.0`, `TARGETED_DEVICE_FAMILY = "1,2"`. The iPad plist allows all four orientations (the portrait lock applies to phones only, `main.dart`). |
| Icons and launch screen | Full `AppIcon.appiconset`, including 1024; `LaunchScreen.storyboard` |
| **Privacy manifest** | **Added:** `ios/Runner/PrivacyInfo.xcprivacy`, a Resources build-phase member. `NSPrivacyTracking=false`, no tracking domains. Collected data types (linked, not tracking, App Functionality): Name, Email, Phone, Other user contact info, Purchase history, User ID, Device ID (FCM). No required-reason API in the Runner's own code. Flutter, FirebaseCore, FirebaseMessaging, path_provider, share_plus and url_launcher are on Apple's [SDK list](https://developer.apple.com/support/third-party-SDK-requirements/) and ship their own manifests and signatures. Confirm no ITMS-91xxx warning on the first upload. |
| Account deletion in app (5.1.1(v)) | Profile → Delete account, with request status; web page as well |
| Login (4.8) | Only the company's own account system; no third-party social login, so no equivalent login option is required |
| **Payments (3.1.3(e))** | Tickets to physical events are "goods and services outside of the app". In-app purchase must **not** be used; the website's card gateways are used. |
| APNs | `aps-environment` entitlement and `remote-notification` background mode (B7 at signing) |
| Export compliance | `ITSAppUsesNonExemptEncryption = false` (HTTPS only) |
| Camera | `NSCameraUsageDescription` (EN) explains the staff ticket scanner. No image is collected (not a privacy-label data type) |
| Review demo | Offline demo build is for internal QA and Appetize only. **The store build is production**, and reviewers use L5. |

**App Privacy answers draft:** the same data types as the manifest; nothing used for tracking. Firebase states that FirebaseMessaging "records the APNs token and associates it with a collected app installation ID" ([Firebase](https://firebase.google.com/docs/ios/app-store-data-collection)).

**Review notes draft:** "TKT House sells tickets to live events (physical services, guideline 3.1.3(e)); payment happens on our card gateway's page. Reviewer account: [L5]. Account deletion: Account → Profile → Delete account (request reviewed by staff; the account becomes read-only until completed). No in-app purchases."

**TestFlight:** the `testflight` job in `mobile-ios.yml` is manual and refuses to start without the `APPLE_*` and `ASC_*` secrets. **No signed IPA has been produced and nothing has been uploaded.**

## 6. Ticket / QR security (S1–S3)

Details: `docs/mobile/12-security-findings.md` §1. Evidence: `tests/Feature/TicketAccessSecurityTest.php`, which has one section per finding.

| Finding | Implementation | Compatibility | Default / switch | Rollback |
|---|---|---|---|---|
| **S2** | `TicketAccess` grants: 256-bit random tokens, stored as SHA-256 only; bound to one ticket; per-purpose expiry and use limit; revocable (`tickets:revoke-links`); refused for canceled or deleted tickets. Recovery page and e-mail flow (addresses on file only, same answer for unknown numbers or e-mails, silent rate limits). no-store, no-referrer, noindex; no analytics or pixel on these pages; provider errors redacted before logging. | Every old link (`/t/{n}`, signed `/tickets/public/…`) lands on the recovery page. No PDF is ever served by number. Account, app and admin routes are unchanged. | Code, no switch (the `legacy` mode was removed) | Never back to number-based PDFs; block the old paths at the web server if a revert is unavoidable |
| **S3** | `QrImage` draws every QR on the server: web pages, PDFs, e-mails, admin, mobile API. The external renderer and `TICKET_QR_RENDERER` were removed. | The same payload is encoded (the test decodes the PNG back to it), so scanners are unaffected | Code | Never back to the external renderer |
| **S1** | `TKH-` + 26 random letters, uniqueness-checked; strict scanner mode | Scanner protocol unchanged; legacy and new tickets scan; duplicate, refunded and guessed scans are refused (tested) | `TICKET_SECURE_QR_PAYLOAD=false`, `TICKET_SCANNER_STRICT=false` (**not enabled**) | Env off + `config:clear` |

## 7. Website changes in this PR that need separate approval before deployment

1. **S2** ticket grants, recovery page and e-mail, `ticket_download_grants` table (additive), no-store headers on ticket pages.
2. **S3** local QR rendering.
3. Account-deletion system and frozen account. Package: `ACCOUNT_DELETION_RELEASE_PACKAGE.md`.
4. No Google/Meta tags on the ticket-access pages.
5. `id="refunds"` anchor on the Terms page (text unchanged).
6. Mobile API, push, checkout and staff scanner services (flagged **off**: `MOBILE_CHECKOUT_ENABLED`, `MOBILE_STAFF_SCANNER_ENABLED`).
7. S1 switches (code present, **off**).

None of these is deployed. The policy texts in `docs/legal-drafts` are proposals: they are not wired into any page.

## 8. CI

**Root causes found, with fixes:**

1. **Duplicate runs.**
   - *Cause:* every commit started the mobile workflows twice, once for the branch `push` and once for `pull_request`. That gave 6 macOS jobs instead of 3 on a constrained pool, and the cancelled runs were the "not acquired by Runner … macOS arm64 capacity" annotations.
   - *Fix:* workflows now trigger on `pull_request` and `workflow_dispatch` only. Concurrency is keyed by PR number, and only a newer commit cancels a run. Manual runs are never cancelled.
2. **iOS demo-tour failure.**
   - *Symptom:* "RenderFlex overflowed by 5.180456787109439e+22 pixels" on a disposed flex, 420×739 at offset 49.
   - *Root cause:* traced to the checkout step column, under the 49 px step header. Its only non-flexible child is the bottom bar, a `SafeArea`. For one frame the simulator reported a bogus bottom inset of about 5.18e22 px.
   - *Reproduction:* `test/widget/bottom_safe_area_test.dart` reproduces the exact overflow with the old widget.
   - *Fix:* `BottomSafeArea` clamps non-finite, negative or over-64 px insets. It is used by all bottom action bars, and real insets are unchanged (tested).
3. **Smoke checks.** The fixed `sleep 25` was replaced by condition waits: first frame (Android) or the process appearing (iOS), then a 15 s same-process stability window. The SIGPIPE false negative was already fixed in `e74c040`.
4. **Independent results.**
   - The iOS simulator build/launch and the demo tour are separate jobs.
   - A new **Laravel API regression** workflow covers the mobile API, deletion, the frozen account, ticket security and issuance.

**Results for the final commit:** commit `a71377f` (the last commit that changes code; the readiness doc commit after it is docs-only).

| Job | Run | Result |
|---|---|---|
| Laravel API regression tests (mobile API, deletion, ticket security) | [48675454014](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675454014/job/149612158823) | ✅ success |
| Flutter: Analyze and test | [48675453955](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453955/job/149612310057) | ✅ success |
| Build Android (dev / demo / prod-path) | [48675453955](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453955/job/149613083576) | ✅ success |
| Install, launch and tour on an Android emulator | [48675453955](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453955/job/149615892016) | ✅ success |
| Android: Real API journey (this commit's Laravel, synthetic data, fake gateway) | [48675453955](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453955/job/149613083551) | ✅ success |
| iOS Simulator: build, install, launch, Appetize ZIP | [48675453950](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453950/job/149613261886) | ✅ success |
| iOS Simulator: demo tour (integration_test) | [48675453950](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453950/job/149613261389) | ✅ success |
| iOS Simulator: real API journey | [48675453950](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453950/job/149613261985) | ✅ success |
| iOS release build (no code signing) | [48675453950](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453950/job/149613261823) | ✅ success |
| Signed IPA → TestFlight | [48675453950](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48675453950/job/149616926696) | ⏭ skipped (manual; secrets not provided) |


## 9a. Test results (2026-12-15, finalization round)

| Category | Result |
|---|---|
| Laravel full suite, branch vs pristine `main` `1ce4cb7` (separate worktree, own `composer install`) | Branch **1056** tests, `main` **859**. Both: 55 failures + 6 errors = **61 failing, the identical set** (0 new, 0 fixed). They are pre-existing: `ExpressCheckoutTest` 25, `ExpressCheckoutIdentityTest` 12, `CheckoutWizardTest` 8, `FrontendV2Test` 4, `CheckoutBuyerValidationTest` 3, promo/ticket-rules 4, and 5 single tests. All **197** branch-only tests pass. |
| Staff scanner API (two-step) | `StaffScannerApiTest` 11/11 on SQLite. On local MariaDB 10.11, with `ScannerAdmissionTest`, `ScannerHardeningTest` and the MySQL race suite: 50/50 |
| Fawaterk v3 through the app (mock) | `MobileFawaterakV3Test` 2/2 (52 assertions). **Not a sandbox test.** |
| `tests/Feature/Api` | 120/120 before the v3 test was added |
| Flutter analyze / test | No issues / **117 passed**, 11 skipped (`real_api` + screenshot generators), 0 failed |
| l10n | EN and AR key sets identical; no untranslated value |
| Android demo release APK (local) | `com.tkthouse.app.demo`, targetSdk 36, 3 ABIs, CAMERA permission present, `zipalign -c -P 16` OK, 77.5 MB, sha256 `1d746420c14f6112…` |
| Production AAB | **Refused by design:** "Production release builds must be signed with the TKT House upload key" (no key, L8) |
| Gateway sandbox, staging, physical devices | **Not run** (B2, B5) |

## 9. Test results (2026-12-10, this round)

| Category | Result |
|---|---|
| Laravel: full suite, branch vs **same-day pristine `main`** (`1eb09c8b`, fresh worktree, own `composer install`) | Branch: **963** tests, 871 passed, **60 failed**, 19 skipped, 13 risky. `main`: **793** tests, 701 passed, **60 failed**, 19 skipped. **The failing sets are identical: 0 new failures, 0 fixed.** All **170** branch-only tests pass. The 60 are pre-existing and largely date-dependent. |
| Ticket security (S1/S2/S3) | `TicketAccessSecurityTest` 19/19, `TicketSecuritySwitchesTest` 2/2. Updated `RefundEndToEndJourneyTest` 11/11, `CustomerPortalTest` 22/22 |
| Staging preflight | `StagingPreflightTest` 9/9 (including running the real script, which exits 1 on a non-staging config) |
| Payments (fake gateway and simulated provider responses) | Lifecycle steps 1–15: 1/1. `PaymentSettlementTest` 14, `CheckoutPaymobCallbackTest` 17, `WebhookTrackingTest` 23, `PaymentEnvironmentTest` 23, refunds 47: all pass. `PaymentSecurityTest` 35/36: the one failure also fails on `main` (date-dependent) |
| Account deletion and freeze | 38/38 |
| CI Laravel regression job (expanded set) | 318 tests locally, all passing |
| Flutter analyze | No issues |
| Flutter tests | **93 passed**, 9 skipped (`test/real_api`, which skips without a server; it runs in the CI real-API jobs), 0 failed |
| Android release APK (demo flavor) | target SDK 36; `arm64-v8a`, `armeabi-v7a`, `x86_64`; `zipalign -c -P 16` verification successful; sha256 `b0713997…bb44b938` |
| Android emulator and real-API, iOS simulator and real-API, iOS release compile | CI (§8) |
| Gateway sandbox (Paymob/Fawaterak) | **Not run: BLOCKED (B2).** Fake-gateway results are not sandbox results. |
| Staging | **BLOCKED (B2):** no approved host; no staging domain has been invented |
| Physical devices | Not run (B5) |

Skipped and flaky tests:
- 19 Laravel tests are skipped (MySQL-only concurrency tests and similar), on `main` too.
- 9 Flutter tests are skipped (`real_api`).
- No flaky test was observed this round. The macOS "runner not acquired" cancellations of earlier rounds were capacity problems, not test failures.

## 10. Artifacts

| Artifact | Status |
|---|---|
| Demo APK (offline, "DEMO") | CI artifact `tkthouse-demo-apk`; Appetize https://appetize.io/app/tflxzywoqwi7cyjq6zcnnhpioy (v3, **unchanged**) |
| iOS simulator ZIP (demo) | CI artifact `tkthouse-demo-ios-simulator`; Appetize https://appetize.io/app/eyr6llrtjv37w37beq3htmx3ia (v2, **unchanged**) |
| Staging API package | Builds (`deploy/staging/build-package.sh`; CI workflow `staging-api-package`). Not deployed. |
| Staging APK / staging iOS simulator ZIP | **Not built:** no `STAGING_API_BASE_URL`. The CI steps exist and refuse production hosts. |
| Production AAB (signed) | Not built: no upload key (L8) |
| Signed IPA / TestFlight | **None** (no Apple credentials) |

## 11. Deployment steps that need explicit approval (none has been done)

1. **Website release** (B1 + B3): `ACCOUNT_DELETION_RELEASE_PACKAGE.md` §5–7 and doc 12 §1.4. Backup, additive migrations, queue worker, scheduler, verification with synthetic data, the real scanner device.
2. **Policies** (L2–L4): publish the approved texts. Only then add the deletion URL in Play Console.
3. **Staging** (B2): provision; preflight; deploy the package; run the app journeys and the sandbox procedure (doc 16 §3).
4. **S1 switches:** secure payload, then strict scanner (doc 12 §1.4), each after a real-device test.
5. **Store submissions:** after 1–3, with the L5–L8 inputs.
