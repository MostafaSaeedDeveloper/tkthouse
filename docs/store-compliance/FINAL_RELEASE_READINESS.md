# TKT House app: final release readiness (authoritative)

**Date of this audit:** 2026-12-10.

**Branch:** `claude/adoring-allen-ypn81a`. **PR:** 176 (Draft). **`main`:** untouched at `1eb09c8b`. **Production:** untouched.

This file is the single place for the launch verdict and the launch blockers. Detail lives in these docs:

- `docs/mobile/11`: feature parity.
- `docs/mobile/12`: security findings and switches.
- `docs/mobile/13`: store setup, signing and TestFlight.
- `docs/mobile/14`: account deletion.
- `docs/mobile/10`: builds, environments and staging.

**Evidence rules used throughout:**

- "Passed" means it was executed and the result was observed.
- A test that used the **fake** gateway is never reported as a Paymob or Fawaterak sandbox test.
- Nothing was published to either store, deployed, or run against production.

---

## 1. Verdicts

| Platform | Verdict | Why (short) |
|---|---|---|
| **Android (Google Play)** | **NOT READY: CRITICAL BLOCKERS** | Code side is store-conformant: target API 36, 64-bit, 16 KB-aligned, AAB path, minimal permissions, in-app and web deletion, no Play Billing needed for live-event tickets. Launch is still blocked by **B1** (live ticket-link vulnerability S2, plus S1), **B2** (no staging, no gateway-sandbox run), **B3** (deletion system and privacy policy not live) and the external signing/console inputs. |
| **iOS (App Store)** | **NOT READY: CRITICAL BLOCKERS** | Same server-side blockers. The Xcode 26 / iOS 26 SDK build works and the privacy manifest is now present. On top of that, no signed IPA or TestFlight build exists (no Apple credentials), and App Review needs a working reviewer account against a live, approved backend. |

Once B1–B3 are closed, both move to **READY EXCEPT FOR EXTERNAL REQUIREMENTS** (signing, console forms, listings, device test). The developer-side code work for that state is done in this PR.

## 2. Core features: verification level per platform

Legend: ✅ done and observed · ⚪ not done · ⛔ blocked (external). **Gateway sandbox, staging and production are ⛔/⚪ for every row.**

| Feature | Code | Automated tests | Android (emulator, CI) | iOS (simulator, CI) | Real Laravel API (this branch, fake gateway) | Gateway sandbox | Staging | Production-ready |
|---|---|---|---|---|---|---|---|---|
| Browse home / events / event details | ✅ | ✅ Laravel + Flutter | ✅ demo tour + real-API journey | ✅ demo tour + real-API journey | ✅ | n/a | ⛔ | ⚪ |
| Sign in (password), sign out, token revocation | ✅ | ✅ | ✅ | ✅ | ✅ | n/a | ⛔ | ⚪ |
| E-mail-code sign-in, registration, forgot password | ✅ | ✅ | ⚪ (not in the device journeys) | ⚪ | ✅ API tests only | n/a | ⛔ | ⚪ |
| Ticket selection, promo, fees, holders, order placement | ✅ | ✅ | ✅ | ✅ | ✅ | n/a | ⛔ | ⚪ |
| **Payment (Paymob / Fawaterak)** | ✅ | ✅ **fake gateway only** | ✅ fake gateway page | ✅ fake gateway page | ✅ fake | **⛔ never run** | ⛔ | ⚪ |
| Payment status / retry / failure: no ticket | ✅ | ✅ | ✅ (demo) | ✅ (demo) | ✅ | ⛔ | ⛔ | ⚪ |
| Digital tickets: QR, PDF, invoice | ✅ | ✅ | ✅ | ✅ | ✅ | n/a | ⛔ | ⚪ (blocked by S1/S2) |
| Push notifications | ✅ | ✅ fake FCM | ⚪ no Firebase project | ⚪ no APNs key | ⚪ | n/a | ⛔ | ⚪ |
| Profile, e-mail change, password | ✅ | ✅ | ⚪ | ⚪ | ✅ API tests | n/a | ⛔ | ⚪ |
| Account deletion (app, web page, admin, frozen account) | ✅ | ✅ 31 Laravel + Flutter widget | ⚪ | ⚪ | ✅ API tests + local isolated server screenshots | n/a | ⛔ | ⚪ (not deployed) |
| Support: contact, refunds & cancellations, privacy, terms | ✅ | ✅ widget test | ⚪ | ⚪ | n/a (website pages) | n/a | ⛔ | ⚪ (`#refunds` anchor not deployed; privacy policy lacks app section) |

The detailed website ⇄ API ⇄ app matrix is in `docs/mobile/11`. **Missing by design:** wallet passes, notification inbox, manual payment methods, affiliate links. **Partial:** push, because it has no real provider.

## 3. Launch blockers

### 3a. Developer / technical

| ID | Description | Severity | Platform | Responsible | Exact resolution | Verification | Status |
|---|---|---|---|---|---|---|---|
| **B1** | **S2:** `GET /t/{ticketNumber}` on the **live** site gives any ticket's PDF and QR without authentication. Numbers are predictable. **S1:** the QR payload is the guessable ticket number. **S3:** QR images come from a third party. | **Critical** (S2, S1); High (S3) | Website (both apps depend on it) | Developer + owner approval | Fixes are built and switched off. Roll out as in §6: S2 `legacy`→`verify`, S3 `local`, S1 secure payload then strict scanner. Each step needs separate approval, and scanner checks must be done on staging with the real scanner device. | `TicketSecuritySwitchesTest` (5, passing); staging scan of old and new tickets; an attempt to fetch `/t/{n}` without `k` returns 404 after `verify` | **Open: public-launch blocker** |
| **B2** | No staging host, so nothing has been verified outside CI. No Paymob/Fawaterak **sandbox** payment from the app. | Critical | Both | Owner (host, sandbox keys) → developer (run) | Provision the isolated staging (`deploy/staging/`, `docs/mobile/10` §6) with synthetic data and sandbox keys. Then run the real-API journeys and the sandbox matrix: success, decline, abandon, late callback, webhook-only. | CI `real-api` jobs pointed at staging; recorded sandbox transaction ids | **BLOCKED: no authorized host** |
| **B3** | The account-deletion system (`/account/delete`, admin review, frozen account) is **not deployed**. The live privacy policy does not cover the app. | Critical for both stores | Both | Owner approval → developer deploy; legal for the text | Deploy to staging, then production with approval. Publish the reviewed policy (draft: `privacy-policy-app-addendum-DRAFT.md`). Enter `https://tkthouse.com/account/delete` in Play **after** it is verified live. | Live `GET /account/delete` returns 200 in EN and AR; a request with a synthetic account works end-to-end on staging | Open |
| B4 | Push has never reached a device: no Firebase projects, no APNs key | Medium (push is optional at launch) | Both | Owner (Firebase/Apple) → developer | Create Firebase staging/production apps and upload the APNs key. Set `PUSH_ENABLED` with an allowlist and send one push to a synthetic device. | Received notification screenshot | Open |
| B5 | No physical-device test (only emulator and simulator) | High | Both | Owner (devices) + developer | Install the staging build on 1 Android phone and 1 iPhone. Run the journey, scan a ticket with the real scanner. | Screenshots + scan log | Open |
| B6 | `.well-known` (App Links / Universal Links) not deployed | Low (links fall back to the browser) | Both | Developer + owner | Deploy the templates in `docs/mobile/well-known/` with the release SHA-256 and team id. Add `applinks:` to entitlements. | `pm verify-app-links`; iOS Notes tap | Open (optional for launch) |
| B7 | iOS `aps-environment` is `development` in `Runner.entitlements` | Low (Xcode rewrites it for App Store export) | iOS | Developer at signing time | Confirm on the first signed IPA that the entitlement is `production` (export method `app-store`) | `codesign -d --entitlements` on the IPA | Open (check at signing) |
| — | ~~iOS demo-tour flake~~ | — | iOS CI | Developer | **Fixed:** root cause (bogus bottom inset → overflow) clamped, reproduced in a host test; CI deduplicated (see §8) | §8 results | Fixed in this PR |
| — | ~~Frozen-account gaps (website forms, orders, reset links)~~ | — | Website + API | Developer | **Fixed:** `AccountFreeze` on every entry point (`docs/mobile/14` §5) | `AccountFreezeTest` (7) | Fixed in this PR (not deployed) |
| — | ~~No iOS privacy manifest~~ | — | iOS | Developer | **Fixed:** `ios/Runner/PrivacyInfo.xcprivacy` (no tracking; data types as §5) | Compiled in CI `release` job; confirm with no ITMS-91xxx warning on the first upload | Fixed; upload check pending |

### 3b. Business / legal decisions (not developer tasks)

| ID | Decision needed | Who | Blocks |
|---|---|---|---|
| L1 | Approve the S1/S2/S3 rollout dates and the old-link cut-over (B1) | Owner + operations (scanner team) | Public launch |
| L2 | Privacy policy: app section, Arabic version, legal entity, retention periods, data-protection contact. Nothing has been invented; there are brackets in the draft. | Owner + counsel | Both store submissions |
| L3 | Terms page uses the brand **"TicketEasy"** in several clauses (fees, refunds), next to "TKTHOUSE". Confirm which brand is right before reviewers read it. The page is English only. | Owner + counsel | Store review (consistency) |
| L4 | Deletion policy items in `docs/mobile/14` §8: handling period, public timeframe, retention, who processes, and confirming that paying an already-placed order is allowed while frozen | Owner + counsel | B3 |
| L5 | **Reviewer access.** Reviewers must not need a real card. Choose one: (a) a reviewer account on production with an approval-required event, so booking ends at "awaiting approval" with no payment; or (b) a free test event; or (c) let reviewers stop at the payment page. Provide the reviewer account. | Owner | Both store submissions |
| L6 | Content rating / age rating answers. Events include nightlife; the terms mention age checks at the door. Answer from the real catalogue. | Owner | Both |
| L7 | Store listing copy, screenshots of the **production** build, support URL, marketing URL, category | Owner (draft in §4/§5) | Both |
| L8 | Developer accounts, Play App Signing / upload key, Apple certificates and profiles, App Store Connect API key | Owner | Both |

## 4. Google Play

Requirements were checked on 2026-12-10 against official Google pages.

**Passed (verified in this repo/build):**

| Requirement | Evidence |
|---|---|
| Target API level 36 (required since 31 Aug 2026) | `aapt2 dump badging` of the release APK: `targetSdkVersion:'36'`, compileSdk 36 |
| 64-bit | `native-code: 'arm64-v8a' 'armeabi-v7a' 'x86_64'` |
| **16 KB page size** (updates must support it from **1 Feb 2027**, [developer.android.com](https://developer.android.com/guide/practices/page-sizes)) | Every `lib/arm64-v8a/*.so` and `lib/x86_64/*.so` has LOAD alignment ≥ 16384 (`libflutter.so`/`libapp.so` 65536). `zipalign -c -P 16 -v 4` → "Verification successful". |
| Permissions minimal | INTERNET, POST_NOTIFICATIONS, plus WAKE_LOCK, ACCESS_NETWORK_STATE and C2DM RECEIVE from Firebase Messaging. No location, contacts, camera or storage. |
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
| Shared | Payment providers receive buyer details during payment (on the website page). Firebase acts as a service provider. Counsel to confirm "shared" vs "service provider" treatment. |

**Store listing draft (owner to edit):**

- Title: "TKT House".
- Short description:
  - EN: "Book tickets to TKT House events and keep them on your phone."
  - AR: "احجز تذاكر فعاليات TKT House واحتفظ بها على هاتفك."
- Full description: the same points as the website's about page, plus: book in a few steps, pay securely on the payment provider's page, QR tickets and PDF, order history and invoices, booking notifications, account deletion.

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
| Review demo | Offline demo build is for internal QA and Appetize only. **The store build is production**, and reviewers use L5. |

**App Privacy answers draft:** the same data types as the manifest; nothing used for tracking. Firebase states that FirebaseMessaging "records the APNs token and associates it with a collected app installation ID" ([Firebase](https://firebase.google.com/docs/ios/app-store-data-collection)).

**Review notes draft:** "TKT House sells tickets to live events (physical services, guideline 3.1.3(e)); payment happens on our card gateway's page. Reviewer account: [L5]. Account deletion: Account → Profile → Delete account (request reviewed by staff; the account becomes read-only until completed). No in-app purchases."

**TestFlight:** the `testflight` job in `mobile-ios.yml` is manual and refuses to start without the `APPLE_*` and `ASC_*` secrets. **No signed IPA has been produced and nothing has been uploaded.**

## 6. Ticket / QR security (S1–S3)

Release blocker B1. Details and the full rollout are in `docs/mobile/12` §1.

| | Status in code | Default | Scanner impact | Rollout (each step separately approved) | Rollback |
|---|---|---|---|---|---|
| S2 `/t/{n}` | `TICKET_SHORT_LINK_MODE=legacy\|verify\|disabled`; new links carry `k=` (HMAC) | `legacy` (today's behaviour) | None | Deploy `legacy` → wait out live links → `verify` | env back to `legacy` + `config:clear` |
| S1 QR payload | `TICKET_SECURE_QR_PAYLOAD`, `TICKET_SCANNER_STRICT` | off | New tickets get `TKH-…`; the scanner already looks up by payload. Old tickets keep working until strict mode. | Secure payload (test on the real scanner at staging) → strict mode after old events | env off; issued tickets are never rewritten |
| S3 QR renderer | `TICKET_QR_RENDERER=local` | remote | None (same payload) | Check one e-mail and one PDF on staging | env back |

Tests: `TicketSecuritySwitchesTest` 5/5 passed on 2026-12-10 (local, and in the new `Laravel API regression` CI job). **No production QR format or scanner behaviour was changed.**

## 7. Website changes in this PR that need separate approval before deployment

1. Account-deletion system: public page, admin, workflow, e-mails, additive migrations (`docs/mobile/14`).
2. **Frozen account while a deletion request is open.**
   - Website profile, e-mail and password forms, password-reset links and new orders are refused for those accounts only.
   - The API answers `409 deletion_pending`.
   - Every other customer is unaffected (tested).
3. Deletion-completed e-mail now says it does not cover backups or payment providers' own records (EN/AR).
4. `id="refunds"` added to the Cancelled Events clause of `/terms-and-conditions`. The text is unchanged; this is an anchor for the app's "Refunds & cancellations" link.
5. Ticket-security switches S1–S3 (off by default).
6. Mobile API, push and checkout services (feature-flagged, off).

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

**Results for the final commit:**

Commit `4b91162`, one run per workflow (no duplicates), first attempt, no reruns:

| Required result | Job | Run | Result |
|---|---|---|---|
| Flutter analyze and tests | Mobile (Android) › Analyze and test | [48663216646](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48663216646) | ✅ |
| Android build | Mobile (Android) › Build Android | same | ✅ |
| Android emulator demo tour | Mobile (Android) › Install, launch and tour | same | ✅ |
| Android real-API journey | Mobile (Android) › Real API | same | ✅ |
| iOS simulator build | Mobile (iOS) › build, install, launch, Appetize ZIP | [48663216659](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48663216659) | ✅ |
| iOS simulator demo tour | Mobile (iOS) › demo tour | same | ✅ |
| iOS real-API journey | Mobile (iOS) › real API journey | same | ✅ |
| iOS release compile | Mobile (iOS) › release build (no code signing) | same | ✅ |
| Laravel API regression | Laravel API regression | [48663216750](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48663216750) | ✅ |
| Signed IPA → TestFlight | Mobile (iOS) › testflight | same | skipped (manual; no secrets) |

One green run does not prove the flake is gone. What closes it is the reproduction test plus the clamp. On the previous commit `9b418f6`, one iOS job was again "not acquired by runner" (macOS capacity, no test ran). That is GitHub-hosted capacity and can recur; it is not a test failure.

## 9. Test results (2026-12-10)

See the PR description for the run links of the final commit. The numbers below were measured in this session.

| Category | Result |
|---|---|
| Laravel: full suite, branch vs **same-day pristine `main`** | Branch: 937 tests, 845 passed, **60 failed**, 19 skipped, 13 risky. Pristine `main` (`1eb09c8b`, same day, same machine): 793 tests, 701 passed, **60 failed**, 19 skipped. **The failing sets are identical**: 0 new failures and 0 fixed (pre-existing on `main`, largely date-dependent). All 144 tests that exist only on the branch pass. |
| Laravel: deletion + frozen + API + ticket security (targeted) | 181 passed / 0 failed locally. `PaymentSecurityTest::test_the_retry_job_finishes_issuance_when_no_callback_ever_repeats` fails on **`main` too** (pre-existing), so it is excluded from the CI job and listed in the full-suite comparison. |
| Flutter analyze | No issues |
| Flutter tests | 92 passed, 9 skipped (the `test/real_api` suite skips without a server; it runs in the CI `real-api` jobs), 0 failed |
| CI jobs (final commit `4b91162`) | 9/9 required results ✅ (§8); TestFlight skipped |
| Gateway sandbox (Paymob/Fawaterak) | **Not run: BLOCKED (B2).** The fake-gateway passes above are not sandbox results. |
| Staging | **BLOCKED (B2)** |
| Physical devices | **Not run (B5)** |

## 10. Artifacts

| Artifact | Status |
|---|---|
| Demo APK (Android, offline, "DEMO") | CI artifact `tkthouse-demo-apk`; Appetize https://appetize.io/app/tflxzywoqwi7cyjq6zcnnhpioy (v3, unchanged) |
| iOS simulator ZIP (demo) | CI artifact `tkthouse-demo-ios-simulator`; Appetize https://appetize.io/app/eyr6llrtjv37w37beq3htmx3ia (v2, unchanged) |
| Staging APK | Not built: `config/staging.json` has no URL (B2) |
| Production AAB (signed) | Not built: no upload key (L8) |
| iOS release archive | Unsigned compile only (`flutter build ios --release --no-codesign`) |
| Signed IPA / TestFlight | **None** (no Apple credentials) |
