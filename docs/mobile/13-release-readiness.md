# 13 · Release readiness: stores, iOS signing/TestFlight, launch checklist

**Nothing has been published to Google Play or the App Store, and nothing should be without approval.** The launch verdict, blockers and console drafts are in `docs/store-compliance/FINAL_RELEASE_READINESS.md` (authoritative); this file keeps the setup details. Store requirements below were checked on 2026-12-10 against current public sources. Re-check them on the day of submission.

## 1. Current store requirements and where the app stands

| Requirement (as of Dec 2026) | Source | App status |
|---|---|---|
| Google Play: new apps and updates must target **Android 16 (API 36)** (since 31 Aug 2026) | [Play Console Help: target API level](https://support.google.com/googleplay/android-developer/answer/11926878) | **Met.** `targetSdk` and `compileSdk` = 36 (Flutter 3.50 defaults); built in CI. |
| Google Play: 16 KB memory pages (updates blocked from 1 Feb 2027) | [Android: page sizes](https://developer.android.com/guide/practices/page-sizes) | **Met.** All 64-bit `.so` LOAD segments aligned ≥ 16 KB; `zipalign -P 16` verification successful (release APK, 2026-12-10). |
| Google Play: payments policy | [Play Payments policy](https://support.google.com/googleplay/android-developer/answer/9858738) | **Play Billing must not be used**: tickets for live events are listed as physical services. Apple 3.1.3(e) likewise. |
| Google Play: Android App Bundle (AAB) | Play policy | `flutter build appbundle --flavor prod` works; **upload key not created** |
| Google Play: in-app account deletion **and a web link** to request deletion, declared in the Data safety form | [Play account deletion](https://support.google.com/googleplay/android-developer/answer/13327111) | **Built, not deployed.** In-app request (Profile) and the public page `https://tkthouse.com/account/delete` (no app or sign-in needed; e-mail code). Put that URL in the Data safety form once it is live. |
| Google Play: Data safety form, privacy policy URL | Play policy | Policy exists (`/privacy-policy`). The form must be filled by the owner; see §4 for the data inventory. |
| App Store: build with **Xcode 26 / iOS 26 SDK** (since 28 Apr 2026) | [Apple: SDK minimum requirements](https://developer.apple.com/news/upcoming-requirements/?id=04282026a) | **Met in CI.** `macos-latest` + `latest-stable` Xcode built for the iOS 26.5 simulator. The deployment target stays iOS 15.0. |
| App Store: account deletion inside the app (guideline 5.1.1(v)) | App Review Guidelines | **Built.** Deletion request from Profile, with the reviewed process explained in the app, on the page and in e-mails (`14`). |
| App Store: privacy manifest (`PrivacyInfo.xcprivacy`) | [Apple SDK requirements](https://developer.apple.com/support/third-party-SDK-requirements/) | **Added** to the Runner (no tracking; data types in `docs/store-compliance/FINAL_RELEASE_READINESS.md` §5). Flutter, Firebase and the plugins ship their own. Check the first upload for ITMS-91xxx warnings. |
| App Store: App Privacy "nutrition label" | App Store Connect | Owner fills it in (§4) |
| Sign in with Apple (guideline 4.8) | App Review | **Not required**: the app has only its own e-mail/password accounts, with no third-party social login |
| Push: APNs entitlement | Apple | `Runner.entitlements` with `aps-environment` added. The App ID and profile must have Push Notifications enabled. |

## 2. iOS: signing and TestFlight (external, nothing committed)

Bundle id `com.tkthouse.app`, display name "TKT House", deployment target 15.0, portrait. The icons, launch screen, ATS and `LSApplicationQueriesSchemes` were set in Phase 3.

**Needed from the Apple Developer account owner. Never commit any of these to Git.**

1. Apple Developer Program membership and team id.
2. App ID `com.tkthouse.app` with **Push Notifications** enabled. Add **Associated Domains** only when universal links go live (§3).
3. Apple Distribution certificate (`.p12` + password) and an **App Store** provisioning profile for the App ID.
4. App Store Connect API key (key id, issuer id, `.p8`) with the App Manager role.
5. The app record in App Store Connect (name, SKU, primary language Arabic or English).
6. An APNs auth key (`.p8`) uploaded to the Firebase project, for push.

**GitHub setup.**

- Secrets go in the `testflight` environment: `APPLE_CERTIFICATE_P12_BASE64`, `APPLE_CERTIFICATE_PASSWORD`, `APPLE_PROVISIONING_PROFILE_BASE64`, `APPLE_TEAM_ID`, `ASC_KEY_ID`, `ASC_ISSUER_ID`, `ASC_PRIVATE_KEY_BASE64`.
- Variables: `STAGING_API_BASE_URL`, `STAGING_WEBSITE_URL`.
- Run **Mobile (iOS)** manually with `upload_to_testflight=true` and `testflight_env=staging`. The job refuses to start if any secret is missing. It imports into a temporary keychain, builds `flutter build ipa`, uploads with `xcrun altool`, and deletes the keychain.

**Status.**

- No secrets are configured, so **no signed IPA exists and nothing has been uploaded**.
- Simulator build, launch smoke, demo tour (16 screenshots) and release no-codesign compile **pass in CI** (run 48460634014).
- No physical iPhone has been used.

## 3. Deep links / universal links

- Templates are in `docs/mobile/well-known/`: `assetlinks.json` (needs the release SHA-256) and `apple-app-site-association` (needs the team id).
- Neither is deployed, so **App Links and Universal Links are not verified**. The app handles the allowlisted paths (`/events/{slug}`, `/app/tickets`, `/app/tickets/{id}`, `/app/orders/{n}`). Links carry no tokens.
- To go live:
  1. Publish both files at `https://tkthouse.com/.well-known/` (no redirects, `application/json`).
  2. Add `applinks:tkthouse.com` to the entitlements and the App ID.
  3. Test on real devices with `adb shell pm verify-app-links` and the iOS Notes app.

## 4. Data inventory (for the Play Data safety form and the App Store privacy label)

| Data | Collected | Purpose | Shared |
|---|---|---|---|
| Name, e-mail, phone | Yes (account, orders) | Account, tickets, support | Payment gateways receive the buyer name, e-mail and phone during payment (on the website page) |
| Attendee names, e-mails, phones, gender, social profile | Yes (orders) | Ticket issuance, door checks | No |
| Firebase installation ID / FCM registration token | Yes, if push is enabled | Notifications | Firebase (Google) as processor |
| Purchase history | Yes | Orders, invoices | No |
| Payment card data | **No.** It is entered on the gateway's page and never touches the app or the API. | – | – |
| Device push token, app version, locale | Yes, if push is enabled | Notifications | Firebase (Google) as processor |
| Crash logs / analytics | **None integrated** | – | – |
| Location, contacts, photos | No | – | – |

Encryption in transit: yes (HTTPS only; ATS on; cleartext is allowed only in the dev flavor for the emulator).

## 5. Versioning and rollback

- Version: `pubspec.yaml` `version: 1.0.0+1`. Store builds pass `--build-name`/`--build-number` (CI uses the run number for TestFlight).
- Server: every mobile feature sits behind a flag (`MOBILE_CHECKOUT_ENABLED`, `PUSH_ENABLED`, `TICKET_*`). Rollback means switching the flag off. The API is versioned `/api/v1`; clients ignore unknown fields.
- App: use staged rollout on Play (start at 5–10%) and phased release on the App Store. A store build cannot be pulled back from installed devices, so server flags are the kill switch.

## 6. Launch blockers (all external or needing approval)

1. A **staging host** with sandbox credentials, running this branch with synthetic data. Nothing in this branch has been verified there.
2. **Paymob and Fawaterak sandbox payments** from the app on staging: success, decline, abandon, late callback, webhook only.
3. **S2** (and S1/S3) rollout decisions (`12` §1). S2 is a live vulnerability.
4. Firebase projects (staging, production), the APNs key and one real push to a synthetic device.
5. Android upload key / Play App Signing; Apple certificates, profile and App Store Connect key.
6. Deploy the account-deletion system (`/account/delete`, admin review, processing; built and tested, see `14`) to staging, then production with approval, and decide the policy items in `14` §8. Enter the URL in Google Play only after it is verified live.
7. `.well-known` files deployed, if universal links are wanted at launch.
8. Device test on at least one physical Android phone and one iPhone. **None has been done.**
9. Store listings, screenshots, Data safety and privacy forms (owner).
10. Approval to merge into `main`, run the additive migrations and deploy with every flag **off**.

## 7. CI results for this pass (commit 124690d)

| Workflow run | Job | Result |
|---|---|---|
| [Mobile (Android) 48471962945](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48471962945) | Analyze and test (`flutter analyze`, `flutter test` 85) | ✅ |
| | Build Android (demo, dev, staging-check, prod AAB path) | ✅ |
| | Install, launch and demo tour on an Android emulator | ✅ |
| | **Real API**: `test/real_api` 9/9 against this commit's Laravel, then the booking journey through the real UI on the emulator | ✅ |
| [Mobile (iOS) 48471962944](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48471962944) | iOS Simulator: build, install, launch, demo tour, Appetize ZIP | ✅ |
| | **iOS Simulator real API journey** (same test, this commit's Laravel on the runner) | ✅ |
| | iOS release build (no code signing) | ✅ |
| | Signed IPA → TestFlight | skipped (manual; no Apple secrets) |

Each real-API journey covers:

- sign-in as the synthetic QA customer;
- the event, then adding a General Admission ticket at the server's price (EGP 850);
- buyer, then holder;
- promo `STAGING10` applied by the server;
- paying through the website's **fake** gateway page;
- "You're going!" with the server's total, EGP 807.50 (850 − 10% + 5% fee on the undiscounted subtotal);
- My tickets, then the ticket with QR and PDF button.

Screenshots: `docs/mobile/screenshots/real-api/android/` and `docs/mobile/screenshots/real-api/ios/` (9 each).

**Scope of this evidence.** It shows that the app and this branch's Laravel work together on both platforms, using the fake gateway, a throwaway SQLite DB and synthetic data. It is **not** a Paymob or Fawaterak sandbox test, a staging test or a physical-device test.

An earlier red run (44f3a00) was a bug in the test helper (`expect()` called while the UI test was pumping). The app was not at fault. It was fixed in 124690d.

**Appetize.** These are offline demo builds from CI runs 48465896120 and 48465896142 (commit 44f3a00), where the emulator and simulator demo tours passed. The app code is identical in 124690d; only test files changed. They were uploaded as new versions of the same links:

- Android: https://appetize.io/app/tflxzywoqwi7cyjq6zcnnhpioy (version 3).
- iPhone: https://appetize.io/app/eyr6llrtjv37w37beq3htmx3ia (version 2).
- Both were checked streaming to the Home screen with the DEMO ribbon.
