# 10 · Native builds, environments, staging and device QA (Phase 3)

Status words used in this document, never mixed up:

| Word | Means |
|---|---|
| **Compiled** | The build command finished and produced the package. |
| **Inspected** | The package was opened with `aapt2`/`apksigner`/`keytool` and its manifest, permissions and signature checked. |
| **Installed / Launched** | Put on an Android device or emulator and started. **Not done in Phase 3**: the build machine has no KVM (no emulator) and no phone was connected. |
| **Visually tested** | Screens rendered and looked at. In Phase 3: the same Flutter code rendered by the **web** renderer in Chromium at phone sizes, not on Android/iOS. |
| **End-to-end tested** | A whole booking run from start to tickets. In Phase 3: against the offline demo backend (web renderer) and, in Phase 2, against a local synthetic Laravel. **Never** against staging (none exists yet) or production. |

---

## 1. Environments and flavors

| Flavor (Android) | Config file | App id | Name on phone | Server | Use |
|---|---|---|---|---|---|
| `dev` | `config/development.json` | `com.tkthouse.app.dev` | TKT House Dev | local Laravel, `http://10.0.2.2:8000` (emulator) — plain http allowed **only** in this flavor | development |
| `demo` | `config/demo.json` | `com.tkthouse.app.demo` | TKT House Demo | **none** — recorded synthetic data inside the app | try the app on a phone |
| `staging` | `config/staging.json` (**empty until a URL is supplied**) | `com.tkthouse.app.staging` | TKT House Staging | the isolated staging API (https) | QA on phones |
| `prod` | `config/production.json` | `com.tkthouse.app` | TKT House | `https://tkthouse.com/api/v1` | Google Play |

All four can be installed side by side. Every config holds only public values (environment name, API and website URL).
No key, token or payment credential is compiled into any build.

Guard rails (code: `AppConfig.validate`, `tool/build_android.sh`, tests in `test/unit/deep_links_and_config_test.dart`):

- an empty `API_BASE_URL` refuses to build (script) and refuses to start (app shows "This build is not configured");
- staging/production must be `https` and must not be `localhost`, `127.0.0.1`, `10.0.2.2` or a `.invalid` host;
- the demo build must point at `https://demo.invalid` and **opens no network connection at all** (Dio adapter replaced by
  `DemoBackend`);
- release builds block cleartext HTTP and user-installed CAs (`network_security_config.xml`); only `dev` overrides it.

### The offline demo build

`APP_ENV=demo` replaces the network layer with `lib/src/demo/demo_backend.dart`:

- read endpoints replay **real responses recorded from the Laravel Mobile API** running on a local synthetic database
  (`assets/demo/api_snapshot.json`, 26 responses; only `@example.test` addresses; posters are synthetic images);
- checkout is simulated in memory with the server's rules (fees on the undiscounted subtotal, promo `DEMO10` = 10 %,
  `Idempotency-Key` replay, `expected_total` → `price_changed`, couple holders, already-paid → 409);
- the "payment page" is a sheet titled *Demo payment page — no real money* with **Simulate successful / failed / leave
  pending**. The choice is recorded by the demo *server*; the app then learns the result the normal way, from
  `payment-status`. Tickets are only created by the demo server after a simulated successful payment;
- any password and any 6-digit code are accepted; nothing is sent by e-mail; everything resets when the app restarts;
- every screen carries a yellow **DEMO** ribbon.

It exists so the app can be installed and tried before a staging server exists. It proves the app's screens and flow,
not the backend.

## 2. Build commands (reproducible)

Prerequisites: Flutter **3.50.2** (Dart 3.14.2), JDK 21, Android SDK platform 36 + build-tools 36.0.0.

```bash
cd mobile
flutter pub get
flutter analyze
flutter test
tool/build_android.sh demo      # → build/app/outputs/flutter-apk/app-demo-release.apk  (offline demo, debug-signed)
tool/build_android.sh dev       # → app-dev-debug.apk (local Laravel on the emulator)
tool/build_android.sh staging   # refuses until config/staging.json has the staging URL
tool/build_android.sh prod      # → build/app/outputs/bundle/prodRelease/app-prod-release.aab (needs the upload key)
```

`flutter run --flavor dev --dart-define-from-file=config/development.json` works the same way for a connected device.
For a **phone on the same Wi-Fi** as a development laptop, copy `development.json`, set the laptop's LAN address
(`http://192.168.x.y:8000/api/v1`) and start Laravel with `php artisan serve --host 0.0.0.0`. Never hard-code
`localhost` for a phone: on the phone it is the phone.

### Signing

| Build | Signed with |
|---|---|
| dev, demo, staging | the Android **debug** key (fine for side-loading tests; cannot be published) |
| prod | the **upload key**, read from `android/key.properties` (git-ignored) or the CI secrets `TKT_UPLOAD_STORE_FILE`/`_STORE_PASSWORD`/`_KEY_ALIAS`/`_KEY_PASSWORD`. Without it Gradle **fails** the prod release build on purpose (`*ProdRelease` guard in `app/build.gradle.kts`). |

`android/key.properties` (never committed — `android/.gitignore` ignores it and `*.jks`/`*.keystore`):

```properties
storeFile=/absolute/path/to/upload-keystore.jks
storePassword=…
keyAlias=upload
keyPassword=…
```

Create the key once with `keytool -genkeypair -v -keystore upload-keystore.jks -keyalg RSA -keysize 2048 -validity 10000 -alias upload`,
keep it in a password manager / secure vault, and enrol in **Play App Signing** (Google keeps the app-signing key; the
upload key can be reset if lost).

## 3. Android project (what was set)

- `applicationId`/namespace `com.tkthouse.app` (Kotlin package moved); per-flavor suffix, name and URL scheme.
- Label "TKT House"; launcher icons, **adaptive icon** (black background + official yellow mark) and **themed
  (monochrome) icon** for Android 13+, generated from the website's official favicon by `mobile/tool/make_icons.py`
  (the only source of the mark in the repo: a 256 px raster; a vector master from the brand owner would sharpen the
  largest sizes).
- Native splash: black background + mark, on Android 12+ through the system SplashScreen API and on older versions
  through `launch_background.xml`. No white flash (both themes dark).
- Permissions: `INTERNET` (release builds had none before — a release build could not have reached the API) and
  `POST_NOTIFICATIONS` **declared only**; the app never asks for it until push notifications exist (Phase 4).
- `allowBackup=false`, `fullBackupContent=false`, `dataExtractionRules` excluding everything: the session token in
  encrypted storage is never copied to a cloud backup or another phone.
- `networkSecurityConfig`: HTTPS only, system CAs only (dev flavor overlay allows http for the local server).
- `enableOnBackInvokedCallback=true` (predictive back, Android 14+); GoRouter handles back; the system back from the
  payment browser returns to the app's payment screen which then asks the server.
- Edge-to-edge (`SystemUiMode.edgeToEdge`, transparent bars, required by Android 15 targetSdk 35+); screens pad with
  `SafeArea`/`NavigationBar`.
- Portrait-only on phones (shortest side < 600 dp); tablets may rotate.
- `windowSoftInputMode=adjustResize` (keyboard pushes forms up); `<queries>` for https + Custom Tabs so the payment
  page opens in a Custom Tab on Android 11+.
- minSdk 24 (Android 7.0), targetSdk/compileSdk 36. ABIs: arm64-v8a, armeabi-v7a, x86_64.

## 4. Hosted payment in the native browser

The app opens the server's `/app/pay/{order}` hand-off page with `LaunchMode.inAppBrowserView`: **Custom Tabs** on
Android, **SFSafariViewController** on iOS. The page runs in the system browser engine; the app cannot read it or inject
into it. **Only `GET me/orders/{n}/payment-status` decides what the app shows.** No redirect, deep link, browser close
or app resume marks anything paid.

Changes in Phase 3 (`payment_controller.dart`):

- while the payment page is open, the app asks the server quietly every 5 s (up to 30 min). Only a **final** verified
  state (`paid`, `failed`, `closed`, `review`) ends the wait; `pending`/`unpaid` keep it. This covers iOS, where closing
  the Safari view does not "resume" the app, and payments that settle by webhook while the page is still open;
- `PaymentBrowser.returnsWhenClosed` lets a browser that only returns once closed (the demo sheet) trigger the check
  immediately;
- "start payment immediately" is now an **in-app signal** (`GoRouter extra: StartPayment()`), no longer `?start=1`, so a
  link from outside the app can never open a payment by itself.

The website's callbacks, webhooks and the `/app/pay` page itself were **not changed**. Automatic return to the app
after the gateway (a gateway → app redirect) is **not** added: it would need a change to the live callback flow. The
customer returns with the browser's close/back button (Custom Tabs ✕, Safari "Done"), and the app checks the server.

| # | Case | What the app does | Verified by |
|---|---|---|---|
| 1 | Open | server creates the session → browser opens; double tap opens one | unit tests; demo E2E (web) |
| 2 | Return (close/back) | resume → server check | unit tests (`onResumed`) |
| 3 | Success | server says `paid` → confirmation, tickets refreshed | unit tests; demo E2E (web) |
| 4 | Failure | server says `failed` → "didn't go through", Try again / other method | unit tests; demo E2E (web) |
| 5 | Browser closed without paying | server still `unpaid` → order stays payable, nothing paid | unit test `closing the browser…` |
| 6 | Pending | polled up to 10× at the server's `poll_after_seconds`, then "may take a few minutes" | unit test |
| 7 | Network drop | quiet checks fail silently and continue; result used once online | unit test `network drop…` |
| 8 | App backgrounded | quiet checks + resume check | unit test `paid while…on the payment page` |
| 9 | App killed and reopened | the order stays in the saved draft / pending-payment banner → payment screen asks the server | Phase 2 tests (draft survives restart) |
| 10 | Retry | new session for the same order; already-paid → 409 shows the paid state | unit tests; demo E2E (web) |

**Not yet verified on a real Android/iOS device** with a real Custom Tab / Safari view — that is the first item of the
device QA list below.

## 5. Deep links

| Link | Opens | Sign-in |
|---|---|---|
| `https://tkthouse.com/events/{slug}` | event | no |
| `https://tkthouse.com/app/orders/{n}` | order details | yes → returns there after sign-in |
| `https://tkthouse.com/app/orders/{n}/payment` | payment status for the order (does **not** start a payment) | yes |
| `https://tkthouse.com/app/tickets`, `/app/tickets/{id}` | My Tickets / a ticket | the tab handles sign-out; a ticket needs sign-in |
| `tkthouse://open/app/…`, `tkthouse://open/events/{slug}` | same, custom scheme (`tkthouse-dev`, `tkthouse-demo`, `tkthouse-staging` per flavor) | same |

`deepLinkTarget()` in `app_router.dart` uses path segments only: query strings and fragments are dropped, segments must
match `[A-Za-z0-9._-]{1,120}`, unknown `/app/…` paths go home. No payment token, QR payload or session ever travels in a
link. `/app/pay/*` (the payment hand-off) is **never claimed** by the app, so it always stays in the browser.

**Verified App Links / Universal Links: NOT claimed.** They need:

- Android: `https://tkthouse.com/.well-known/assetlinks.json` (template: `docs/mobile/well-known/assetlinks.json`) with
  the **Play App Signing** SHA-256 fingerprint, served as `application/json` without redirects. The `autoVerify`
  filter is only in the `prod` flavor (`android/app/src/prod/AndroidManifest.xml`).
- iOS: `https://tkthouse.com/.well-known/apple-app-site-association` (template in the same folder) with the Apple Team
  ID, plus the *Associated Domains* capability `applinks:tkthouse.com` added in Xcode (not added yet: it needs the team's
  provisioning profile).
- Publishing those files on the live website is a production change and is **left for approval**. Then test on devices:
  `adb shell pm get-app-links com.tkthouse.app` must show `verified`; on iOS a link in Notes must open the app.

Until then the custom scheme works for QA: `adb shell am start -a android.intent.action.VIEW -d "tkthouse-demo://open/app/tickets"`.

## 6. Staging: what must be supplied (nothing was deployed)

No staging URL was provided, so **no staging server was created or deployed and none is assumed**
(`config/staging.json` is empty on purpose; `config/staging.example.json` shows the shape). To turn it on:

1. **Host**: a separate deployment of this Laravel app (separate server or container, its own `APP_KEY`), reachable over
   **HTTPS** with a valid certificate (e.g. `staging-api.<domain>`). Template: `.env.staging.example`.
2. **Database**: its own empty database (never a copy of production — no real customer data, ever). Run migrations
   there, then `php artisan db:seed --class=MobileStagingSeeder`, which refuses to run unless `APP_ENV` is
   local/staging/testing, mail goes to `log`/`array`, live gateways are off, and every user is `@example.test`.
3. **Storage, cache, sessions, queues**: own disk/bucket; `CACHE_PREFIX`, `REDIS_PREFIX`, `SESSION_COOKIE` set to staging
   values; own queue name/worker.
4. **No real messages**: `MAIL_MAILER=log`, WhatsApp disabled, no push.
5. **Payments**: `PAYMENTS_FAKE_ENABLED=true`, `PAYMENTS_LIVE_GATEWAYS=false`, `PAYMENTS_REFUNDS_LIVE=false`, gateway keys
   empty (or gateway *sandbox* keys only, never live ones).
6. **Mobile API**: `MOBILE_CHECKOUT_ENABLED=true` on staging only; the API is token-based (no CORS needed for the app;
   keep website CORS defaults); rate limits as in production; `LOG_LEVEL=info`, no request bodies in logs.
7. **Give the app the URL**: put it in `config/staging.json`, or set the repository variables `STAGING_API_BASE_URL`
   (and optionally `STAGING_WEBSITE_URL`) so CI builds the staging APK.
8. **QA account**: `qa.customer@example.test` / the password in `MobileStagingSeeder::PASSWORD` (synthetic; rotate per
   environment), promo `STAGING10`, fake card/wallet methods.

Tested here: `tests/Feature/Api/V1/MobileStagingSeederTest.php` (seeds twice idempotently, API serves the data, every
guard refuses production / SMTP / live gateways / non-synthetic users).

## 7. CI (`.github/workflows/mobile-android.yml`)

- Runs on pushes to the mobile branch, on PRs touching `mobile/**`, and by hand. `permissions: contents: read`.
- Pinned Flutter 3.50.2; `analyze` → `test` → demo APK; staging APK only if `STAGING_API_BASE_URL` is set; signed prod
  AAB only when started by hand with *build_production_bundle* and the secrets `TKT_UPLOAD_KEYSTORE_BASE64`,
  `TKT_UPLOAD_STORE_PASSWORD`, `TKT_UPLOAD_KEY_ALIAS`, `TKT_UPLOAD_KEY_PASSWORD` exist (keystore written to the runner's
  temp folder and deleted).
- Packages are **private workflow artifacts** (repository access needed), kept 7 days.
- Never deploys, migrates, publishes to Play, or merges.

## 8. iOS

Configured (not compiled — that needs macOS + Xcode): bundle id `com.tkthouse.app`, display name **TKT House**, icons
from the official mark, dark launch screen, portrait on iPhone, `FlutterDeepLinkingEnabled`, URL scheme `tkthouse`,
`ITSAppUsesNonExemptEncryption=false` (HTTPS only), App Transport Security defaults (no exceptions), deployment target
iOS 15.

**No IPA was built and no iOS build is claimed.** To build:

1. A Mac with Xcode (current), CocoaPods, Flutter 3.50.2.
2. Apple Developer Program membership; create the App ID `com.tkthouse.app` (+ Associated Domains when Universal Links
   are approved); set the Team in Xcode → Runner → Signing & Capabilities.
3. `cd mobile && flutter pub get && cd ios && pod install && cd ..`
4. Simulator: `flutter build ios --simulator --dart-define-from-file=config/demo.json` (or `flutter run`).
5. TestFlight: `flutter build ipa --dart-define-from-file=config/staging.json` (or production) → upload with Xcode
   Organizer / Transporter → internal testers.
6. iOS has no flavors yet: the environment comes from the `--dart-define-from-file` file and all variants share the
   bundle id. Separate side-by-side iOS variants need Xcode schemes/configurations (`Runner-demo`, …) created in Xcode.

## 9. Results of this phase

| Item | Result |
|---|---|
| `flutter doctor -v` | Flutter ✓, Android toolchain ✓ (SDK 36, JDK 21, licenses), Linux desktop ✗ (irrelevant), no Xcode (Linux) |
| `flutter analyze` | no issues |
| `flutter test` | **67/67** pass (52 before Phase 3 + demo backend contract, deep links, config guards, native payment cases) |
| Demo APK (`demoRelease`) | **Compiled, Inspected**: `com.tkthouse.app.demo`, "TKT House Demo", minSdk 24 / target 36, INTERNET + POST_NOTIFICATIONS, `allowBackup=false`, network security config, predictive back, debug-signed, 58.6 MB (all ABIs) |
| Dev APK (`devDebug`) | **Compiled** |
| Staging APK | **Compiled** only as a check with a placeholder `staging.example.com` config (not distributed); the real build refuses until the URL is supplied |
| Prod AAB | refuses without the upload key (✓ guard); **Compiled** with a throwaway local test key to prove the signing path (bundle discarded, key never committed) |
| Emulator | not possible on the build machine (no KVM); done in CI instead — see §12 |
| Physical device | **none used** |
| Visual check | web renderer, Chromium, 320/360/390/430 px, English and Arabic (RTL): home, event, ticket selection, sign-in — no overflow, bottom bar and safe areas OK |
| Demo E2E (web renderer, 360 px) | guest → GA ticket → e-mail code → holder → review → demo gateway **fail** (no ticket) → **Try again** → **success** → "You're going!" → ticket under My Tickets. Only requests leaving the page: Flutter web runtime/fonts (no API) |
| iOS | **not built** (Linux) |
| Laravel full suite | 881 tests; the same 60 pre-existing failures as `main`'s baseline (0 new); Mobile API 88/88 |

### Device QA still to do (needs a phone; checklist)

Install `app-demo-release.apk` (or staging once it exists) and check: launch/splash/icon (incl. themed icon), the 10
payment cases with a real Custom Tab (back button, ✕, switching apps, killing the app), keyboard on every form,
system font size 130–200 %, Arabic, predictive back gesture, small (≤ 5") and large phones, gesture vs 3-button
navigation, edge-to-edge bars, custom-scheme deep links, offline mode, QR brightness/readability at the gate.

### Known issues / limitations

- The demo signs in as the recorded "Demo Customer" whatever e-mail is typed, so the contact shown at checkout is that
  user's.
- Icons are upscaled from a 256 px favicon (looks clean at phone sizes; a vector logo would be better for store art).
- Screenshot / app-switcher privacy (`FLAG_SECURE`) is **not** enabled: it would also stop customers screenshotting
  their own QR as a backup. Product decision pending; QR stays hidden until tapped (Phase 1).
- Production launch blockers from `09-security-production-readiness.md` (S1–S5) remain open and are release blockers.

## 10. Testing the demo in the browser with Appetize.io

The offline demo APK runs on Appetize's cloud Android devices: it needs no server, so nothing is exposed
(no API, no keys; every request it makes is answered inside the app). It is the same APK as the CI artifact
`tkthouse-demo-apk`, which the emulator job installs, launches and tours before it is uploaded.

Requirements of an Appetize-compatible Android build (all met by `app-demo-release.apk`):

- a single installable `.apk` (not an `.aab`), signed (debug signing is fine), not split per ABI;
- contains an `x86_64` and an `arm64-v8a` native library set (Appetize runs both kinds of device images);
- minSdk ≤ the Appetize device OS (ours: 24 = Android 7.0; choose Android 13–15 devices);
- no network needed (the demo has none), no Google Play services needed.

Upload (web): appetize.io → *Upload* → choose `app-demo-release.apk` → platform Android → open the app page →
*Share* gives the public link `https://appetize.io/app/<publicKey>`.

Upload or update (API; the token stays in a secret, never in the repository):

```bash
# new app
curl -sS -X POST https://api.appetize.io/v1/apps \
  -H "X-API-KEY: $APPETIZE_API_TOKEN" \
  -F "file=@build/app/outputs/flutter-apk/app-demo-release.apk" -F "platform=android" \
  -F "note=TKT House DEMO (offline) <commit>"
# new version of the same link
curl -sS -X POST https://api.appetize.io/v1/apps/<publicKey> \
  -H "X-API-KEY: $APPETIZE_API_TOKEN" -F "file=@…/app-demo-release.apk" -F "platform=android"
```

Useful link parameters: `?device=pixel7&osVersion=14.0&scale=75&locale=ar` (Arabic), `&launchUrl=tkthouse-demo://open/app/tickets` (deep link).
Appetize sessions are short (free plans: minutes per session, a monthly quota) and every session starts from a fresh install,
so sign in again each time (any password works in the demo).

**What an Appetize session proves**: the app's screens, navigation, Arabic/English, the booking flow and the demo
payment sheet on a real Android OS image. **What it does not prove**: anything about the Laravel API, the real payment
gateways, callbacks/webhooks or ticket issuance — the demo backend is a simulation inside the app.

## 11. Staging API release package (build only)

`deploy/staging/` builds a self-contained release of the Laravel app for an **isolated staging server**, the same way as a
production release but marked and guarded for staging. Building it deploys nothing.

| File | Purpose |
|---|---|
| `build-package.sh` | `git archive` of HEAD → removes `mobile/`, `docs/`, `tests/`, `.github/`, SQL dumps, `.env` files → `composer install --no-dev` → `tkthouse-api-staging-<sha>.tar.gz` + `.sha256` + `PACKAGE_MANIFEST.txt` (commit, build time, "STAGING ONLY"). Refuses if a key/dump file is found. |
| `preflight.php` | Run on the server before migrations: read-only check that it is APP_ENV=staging, debug off, https, not tkthouse.com, the expected DB, mail to log, WhatsApp off, notification allowlists set, live gateways/refunds off, fake gateway on, staging cache/session prefixes. Exits 1 → STOP. |
| `smoke.sh` | After deploy: events, featured, 401 without token, QA sign-in, me, my tickets; signs out. Refuses production URLs. |
| `RUNBOOK.md` | Step-by-step, including the "before you start" authorization checklist and rollback. |

CI: `.github/workflows/staging-api-package.yml` (manual, or on changes under `deploy/staging/`) builds the package as a
private artifact (`tkthouse-api-staging-package`, 14 days) and checks that preflight refuses a production-like config.
It has no secrets and no deploy step. Verified here: package built (≈495 MB with vendor), contains no `.env`/SQL/mobile/tests,
all 27 `/api/v1` routes load from it, preflight refuses the local and a production-like config and passes a simulated
isolated staging config, smoke test 7/7 against a local synthetic-data server and refuses `https://tkthouse.com`.

## 12. Device verification and browser testing (Phase 3, round 2)

Verified build: commit `759619a`, workflow run
[48427525213](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48427525213) (all jobs green).

| Step | Result |
|---|---|
| Demo APK artifact | `tkthouse-demo-apk` — [download](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48427525213/artifacts/16344538159) (repository access needed; kept 30 days). `app-demo-release.apk`, 58.6 MB, sha256 `57d284ec56c83c3818059bf76a2cf32f918e7c89599283334fdc6e388e8410db` |
| **Installed** | Android 14 emulator (`sdk_gphone64_x86_64`, Pixel 6 profile) on a GitHub runner with KVM: `adb install` → Success |
| **Launched** | from the launcher; after 25 s the process is alive, `com.tkthouse.app.demo/com.tkthouse.app.MainActivity` is the resumed activity, no `FATAL EXCEPTION` in logcat |
| **Visually tested** | 15 device screenshots (launch + 14 tour steps) — artifact `tkthouse-demo-device-evidence` ([download](https://github.com/MostafaSaeedDeveloper/tkthouse/actions/runs/48427525213/artifacts/16347546705)) |
| **End-to-end tested (demo only)** | `integration_test/demo_tour_test.dart` on the emulator: home → events → event → sign in → booking → buyer → holder → promo `DEMO10` → simulated **failed** payment (no ticket) → **Try again** → simulated **successful** payment (order total EGP 807.50 = 850 − 10 % + 5 % fee on the undiscounted subtotal) → My tickets → ticket with QR and the "DEMO ticket — not valid for entry" notice. Passed |
| Appetize.io | uploaded the **same CI artifact**: [https://appetize.io/app/tflxzywoqwi7cyjq6zcnnhpioy](https://appetize.io/app/tflxzywoqwi7cyjq6zcnnhpioy) (Android, `com.tkthouse.app.demo` 1.0.0-demo). Checked: the embed streams the app on a Pixel 7 / Android 14 image and shows the home screen with the DEMO ribbon |
| Physical phone | none used |
| iOS | not built (needs macOS) |

Found and fixed while doing this: signing in from the sign-in screen opened over the Account/Tickets tab stayed on
the sign-in screen after success (router redirects do not apply to pushed pages). It now continues to the requested page
or the account tab (`continueAfterSignIn`).

Demo labelling: DEMO ribbon on every screen; "DEMO booking — simulated" on the review step; the payment sheet says
"Demo payment page — no real money"; "DEMO payment — simulated. No money was charged and no payment gateway was
contacted" on the confirmation; "DEMO ticket — simulated, not valid for entry" under every QR; all QR payloads are
`DEMO-…` values; demo card/wallet are named "(demo — no real payment)".

**These demo results say nothing about the real Laravel payment integration.** The demo's orders, payments and tickets
are produced by `DemoBackend` inside the app; the Laravel checkout, `OrderPlacementService`, gateways, callbacks,
webhooks and ticket issuance are not involved. Those are covered only by the Laravel test suite (fake gateway) and,
later, by staging with sandbox gateways.

