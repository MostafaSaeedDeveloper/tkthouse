# 17 — Native staff QR scanner (Android & iOS)

Status: **built and tested in this branch (PR #176, Draft). Not deployed. Off by default.**
Production use depends on the ticket-security hotfix (PR #178) being reviewed, approved and deployed first. See
"Deployment dependency" below.

## What it is

Event staff sign in to a separate staff section of the TKT House app. There they pick an event and scan ticket QR
codes with the phone's own camera. The scanner is native: CameraX + ML Kit on Android, AVFoundation + Vision on iOS,
through the maintained `mobile_scanner` 7.5.0 plugin. There is no WebView and no redirect to the website. The website
scanner (`/admin/tickets/scanner`) is unchanged and remains the fallback.

**Same two steps as the website scanner.** On the website, reading a QR calls `scannerLookup`, which changes nothing
and shows the ticket with a **Check In** button. Pressing the button calls `scannerStatus` → `TicketCheckIn::apply`.
The app does exactly that. Reading a QR never admits anyone by itself.

```
Phone (Flutter)                                   Laravel (same server as the website)
───────────────                                   ─────────────────────────────────────
1. camera → QR text ──POST /staff/events/{id}/lookup──▶ StaffScannerController::lookup
                                                          │  authorise: staff-scanner token, scanner.access, event
                                                          ▼  TicketCheckIn::find (legacy / secure TKH- / strict mode)
   ticket card ◀── { result: ready | already_checked_in | canceled | refunded | wrong_event | not_found,
                     can_check_in, ticket{minimal} }     no change to the ticket; scan_logs lookup_* row

2. staff press "Check in" ──POST /staff/events/{id}/check-in──▶ StaffScannerController::checkIn
                                                          │  find again with the same code and rules
                                                          ▼  TicketCheckIn::admit → row lock (website engine)
   result card ◀── { result: admitted | already_checked_in | canceled | refunded | wrong_event, admitted }
                                                             scan_logs status_update row (same table as the website)
```

There is **no check-out, undo or reset** of a check-in, in the app or the API (that proposal was canceled). A
checked-in ticket stays checked in.

There is **one check-in engine**: `App\Services\Tickets\TicketCheckIn`. It came in with the hotfix and is shared with
the website scanner. The app API adds authentication, event authorisation and a response shape on top of it. It has
no admission rules of its own. The app records nothing locally and never decides admission.

## Security model

| Rule | Where it is enforced |
|---|---|
| Only accounts with the `scanner.access` permission (spatie roles, the same as the website scanner) can sign in | `StaffAuthController::login` → `StaffScannerAccess::allowed` |
| Customers cannot get a scanner token; staff tokens cannot call customer endpoints and vice versa | separate Sanctum ability `staff-scanner`; `EnsureApiStaffScanner`; `EnsureApiCustomer` |
| Permission is re-checked on **every** request. Removing the permission or disabling the account revokes the token at once (403 `scanner_not_permitted`) | `EnsureApiStaffScanner` |
| Staff only see and scan the events assigned to them (`user_managed_events`); other events get 403 `event_not_permitted`. Accounts with no assignments get current events, like the website scanner | `StaffScannerAccess::events / mayScanFor / lookupScope` |
| Short-lived tokens: 12 h (`MOBILE_STAFF_TOKEN_TTL_HOURS`) | `StaffScannerAccess::issue` |
| The app cannot grant scanner rights: nothing in Flutter config, no hard-coded e-mails | server-only roles and permissions |
| Rate limits: login 10/min/IP plus 5 failures per account+IP; lookups and check-ins 240/min per token each; manual lookups 30/min per account | `routes/api.php`, controllers |
| Responses carry only what the door needs: holder name, ticket type, ticket number, event name, check-in time. No e-mail, phone or order data | `StaffScannerController::ticket` |
| The scanned value is never written to application logs. Unknown codes are logged without it; check-ins log the ticket number, as the website does | `StaffScannerController::notFound`, `TicketCheckIn::log` |
| The staff token is in its own keystore slot (`tkt.staff_token`), never mixed with the customer token. Its own API client, so a staff 401 never signs the customer out | `staff_controllers.dart` |
| Kill switch: `MOBILE_STAFF_SCANNER_ENABLED=false` (default) → every staff endpoint returns 503 `staff_scanner_disabled` and the app tells staff to use the website scanner | `config/mobile.php` |

## Online only

Every scan needs the server's answer. If there is no answer (offline, timeout, server error, rate limit, scanner
switched off), the card is red and says **do not admit**. A red "Offline" banner stays up until a request gets
through again. A timeout is explained: "scan again; if it then says *Already checked in* a moment ago, the first scan
went through". The check-in time is shown, so staff can tell.

There is **no offline check-in**. Doing it safely needs a separately designed sync, anti-replay and
conflict-resolution scheme, and that was explicitly out of scope.

## Staff UX

- **Entry:** Account tab → "Event staff". Visible to everyone; the server refuses accounts without scanner access.
- **Sign-in:** username or e-mail plus password. A clear message for accounts without scanner access.
- **Events:** the permitted events. With exactly one, the scanner opens straight away. Pull to refresh.
- **Scanner:**
  - live preview with a scan frame (only QR codes inside it are read), flashlight and front/rear switch;
  - "Checking with TKT House…" while a request is in flight;
  - a scanned valid ticket shows **"Valid ticket — not checked in yet"** (blue, not green) with holder, type and
    ticket number, and two buttons: **Check in** and **Don't check in — scan next**. Nothing changes until staff
    press Check in; the card does not time out into an admission. A second press while the first is in flight is
    ignored;
  - big result card over the preview; haptics (strong for admitted, vibrate for refusals).
- **Duplicate frames:** ignored while a request is in flight and while a result is shown. The same code is also
  ignored for 3 s after resuming, because the QR is usually still in front of the camera. Typed codes are always sent.
- **Resume:** after a server `admitted`, scanning resumes automatically after 1.8 s. Every refusal waits for "Continue scanning", so
  it cannot be missed.
- **Manual entry:** ticket number or code. Typed lookups are rate-limited on the server. When the camera is denied or
  unavailable, manual entry becomes the main button.
- **Camera permission denied or no camera:** explained in place, with "Try again" and manual entry.
- **Session expiry or permission removed:** back to sign-in with "Your scanner session ended".

**Result cards** (EN/AR, RTL supported). Green appears only for a server `admitted` that also carries
`admitted: true`; `ready` is shown only when the server also sends `can_check_in: true`.

| Server `result` / condition | Card |
|---|---|
| `ready` (lookup) | **Valid ticket — not checked in yet** (blue): holder, type, ticket number, **Check in** button |
| `admitted` (check-in) | **Valid — admit** (green): holder, type, ticket number |
| `already_checked_in` | Already checked in — do not admit (amber), with check-in time |
| `canceled` | Canceled — do not admit (red) |
| `refunded` | Refunded — do not admit (red), with refund note |
| `wrong_event` | Wrong event — do not admit, plus the ticket's event (no personal data) |
| `not_found` | Invalid QR — no ticket found |
| network / timeout / 5xx | Offline / no answer — do not admit |
| 401 / `scanner_not_permitted` | Session ended — sign in again |
| `event_not_permitted` | You may not scan for this event |
| 429 | Too many lookups — wait N seconds |
| 503 `staff_scanner_disabled` | App scanner switched off — use the website scanner |

**Dashboard** (from the server, across all scanners, website included):
- checked in, not yet in, rejected scans, canceled, refunded, and when the server counted them;
- recent scans, paginated ("Load more"), with "you" on this account's scans;
- the last result on this phone;
- refresh and switch event.

## Legacy and secure QR codes

- **Legacy tickets** (QR = ticket number, `sprintf('%06d%03d%02d')`) are accepted, exactly as on the website.
- **Secure payloads** (`TKH-` + 26 letters, issued only when `TICKET_SECURE_QR_PAYLOAD=true`) are matched exactly.
- With `TICKET_SCANNER_REQUIRE_SECURE_PAYLOAD=true`, a ticket that has a secure payload must be presented by it.

All three flags are off by default and stay off until scanner compatibility is confirmed (hotfix runbook).

## Platform configuration

| | Android | iOS |
|---|---|---|
| Permission | `android.permission.CAMERA`; `camera` / `camera.autofocus` features `required="false"` (installs on devices without a camera) | `NSCameraUsageDescription`: "Event staff use the camera to scan ticket QR codes at the door…" |
| When asked | only when the staff scanner opens; customers never see a camera prompt | same |
| Decoder | ML Kit **bundled** (≈5 MB per ABI: `libbarhopper_v3.so` + models). Chosen over the unbundled variant so scanning works at the door with no Google Play Services model download | Apple Vision (system) |
| Min OS | minSdk 24 (plugin needs 23) | iOS 15 (plugin needs 12) |
| Size | demo universal APK 60.7 MB → 77.5 MB (3 ABIs). A Play AAB delivers one ABI (≈ +5–6 MB) | no extra binary |

**Store and privacy notes:**
- Camera frames are processed on the device and never stored or uploaded; only the decoded text is sent to TKT House.
  Play's data-safety form does not count on-device camera processing as collected data.
- Apple requires the purpose string (done). The camera needs no Required-Reason API entry in `PrivacyInfo.xcprivacy`.
- The Arabic camera prompt needs an `ar.lproj/InfoPlist.strings` added through Xcode. This is not done here, so the
  system prompt is English on Arabic phones (listed as a remaining item).

## Demo

In the offline demo build (`APP_ENV=demo`), the staff section runs against the in-app `DemoBackend`:
- synthetic events "DEMO — Synthetic Night" / "DEMO — Second Stage";
- synthetic tickets `DEMO-0001`…`DEMO-0040`:
  - 0001–0002 already in;
  - 0003 canceled;
  - 0004 refunded;
  - `DEMO-9001` belongs to the other event.

Every staff screen shows "DEMO scanner — synthetic tickets. Not a real admission; it never contacts the TKT House
server." The demo build has no network route to any server (`demo.invalid`), so it cannot reach the production
check-in API.

## Deployment dependency (read before enabling)

1. The mobile staff API **requires the hotfix in PR #178** on the server:
   - the `TicketCheckIn` engine;
   - the rule that refuses staff-canceled tickets;
   - the website scanner on the same engine.

   PR #176 carries the same files so it can be built and tested, but the production server must get them through
   the hotfix's own reviewed release. PR #176 must not be merged into `main`, and the two branches are not merged
   into each other.
2. After the hotfix is live and approved:
   - deploy the mobile API code (separately approved);
   - set `MOBILE_STAFF_SCANNER_ENABLED=true` only when the app build that contains the scanner is in staff hands.
3. Give staff accounts the `scanner.access` permission (`scanner` role) and assign their events in the admin panel
   (managed events). Nothing in the app grants rights.
4. Roll back: `MOBILE_STAFF_SCANNER_ENABLED=false`. All staff tokens stop working immediately, and the website scanner
   keeps working. This does not touch ticket downloads, QR values or the website scanner.

## Verification

| What | Evidence | Status |
|---|---|---|
| MariaDB: all branch migrations up/down; scanner race, admission, ticket-access and staff API suites (61) | local MariaDB 10.11 + CI MariaDB job on `4488219` | passed |
| Laravel staff API (11 tests: off by default, token separation, permission removal/disable/expiry, event scoping, lookup changes nothing, check-in only by the separate call, refused at lookup and at check-in, cancel between lookup and check-in, legacy + secure, two devices, manual rate limit, summary/logout, no check-out/reset/scan route) | `tests/Feature/Api/V1/StaffScannerApiTest.php` | passing locally (SQLite and MariaDB) |
| Shared engine (canceled/refunded/duplicate/wrong event/race) | hotfix `ScannerAdmissionTest`, MySQL race test | passing locally (see hotfix docs) |
| Flutter scan logic (lookup results, check-in only after `ready`, single press, dismiss without check-in, inconsistent answers never valid, in-flight lock, duplicate frames, offline, timeout, 401, 403 variants, 429, 503, oversized code, token separation, pagination) | `test/staff/staff_scan_controller_test.dart` (14) | passing locally |
| Flutter UI (sign-in, selector, auto-select, ready card → Check in → admitted, ready card dismissed without check-in, results, auto-resume vs Continue, offline banner, camera denied → manual, session expiry, not-permitted sign-in, dashboard + load more, Arabic RTL) | `test/staff/staff_scanner_widget_test.dart` (10) | passing locally |
| Demo backend contract | `test/staff/staff_demo_test.dart` | passing locally |
| Native build with the plugin | `flutter build apk --release --flavor demo` | built locally; CAMERA permission and ML Kit libraries verified in the APK |
| Real native camera view on the iOS simulator | `integration_test/staff_scanner_device_test.dart`, iOS CI job: passed on `a9d0827`, `4488219` and, with the two-step flow (ready → Check in → admitted), on `412685c`. The simulator has no camera; `mobile_scanner` reported it and the app showed "camera could not start", with manual entry as the main action. The demo flow (ready → Check in → admitted, already in, canceled, wrong event, dashboard) ran through the real app. Screenshots: `screenshots/staff-scanner/ios-simulator-*.png` | passed in CI |
| Real native camera view on the Android emulator (API 34, emulated camera, permission granted by adb) | same test, Android CI job on `4488219` and, with the two-step flow, on `412685c`: passed. The live camera preview (CameraX) ran behind the scan frame, and the demo flow ran through the real app. Screenshots: `screenshots/staff-scanner/android-emulator-*.png` | passed in CI |
| Decoding a printed QR with a physical phone camera | — | **NOT TESTED** (no physical device here) |

Screenshots (EN + AR) are in `screenshots/staff-scanner/` (`en-*`, `ar-*`). They were rendered in a host test with the app's real
fonts. The camera area there is a labelled stand-in, not a camera image.
