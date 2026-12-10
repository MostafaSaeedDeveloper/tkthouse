# TKT House — customer mobile app (Flutter)

Native Android and iOS app for TKT House customers. It talks only to the Laravel API at `/api/v1` (see `../docs/mobile/`). Phase 1 covers events, sign-in/registration and read-only orders and tickets. Phase 2 adds booking, checkout (guest or signed-in) and hosted payment. Notifications are still a placeholder.

## Requirements
- Flutter **3.50.x** stable (Dart 3.14). Material comes from the `material_ui` package.
- Android Studio / Xcode for device builds.

## Run

```bash
flutter pub get
flutter run --flavor dev --dart-define-from-file=config/development.json   # local Laravel
flutter run --flavor demo --dart-define-from-file=config/demo.json         # offline demo, no server at all
```

Android has four flavors (`dev`, `demo`, `staging`, `prod`) that install side by side. Reproducible builds:
`tool/build_android.sh dev|demo|staging|prod` — full guide, signing, staging requirements, deep links, iOS steps and
test status in `../docs/mobile/10-native-builds-and-staging.md`.

`config/*.json` hold **public** values only (`APP_ENV`, `API_BASE_URL`, `WEBSITE_URL`). Non-development builds require HTTPS and refuse localhost. No keys, secrets or signing material live in this repo.

| File | API |
|---|---|
| `config/development.json` | `http://10.0.2.2:8000/api/v1` (Laravel on your machine, seen from the Android emulator; use `127.0.0.1` for the iOS simulator, your LAN address for a phone) |
| `config/demo.json` | none — a frozen snapshot of three public TKT House events (`tool/demo_fixtures`) with demo-only IDs and a synthetic account; simulated payment, DEMO ribbon |
| `config/staging.json` | **empty until a staging URL is supplied** (builds refuse; see `config/staging.example.json`) |
| `config/production.json` | `https://tkthouse.com/api/v1` |

Local backend: `php artisan serve` in the Laravel repo, with a **separate local database and synthetic data**, `MAIL_MAILER=log`, and no gateway keys.

Checkout needs `MOBILE_CHECKOUT_ENABLED=true` on the backend. With it off, the API answers `503 checkout_disabled` and the app shows "Book on the website" instead.

## Checkout and payment

The app never prices anything. Every number on screen comes from the server quote, and the order is created by the website's own `OrderPlacementService`. Details: `../docs/mobile/08-checkout-architecture.md` and `04-payment-flow.md`.

1. **Tickets** (`/checkout/:slug`): quantities go to `POST /checkout/quote`, debounced, and only the newest answer is applied. Couple tickets step by 2.
2. **Buyer**: `POST /checkout/buyer`. A guest needs no password; the server emails a 6-digit code.
3. **Verify**: the code goes to `/auth/otp/verify`, which returns a normal customer token. Every order is placed by a verified customer.
4. **Attendees**: one card per ticket holder, with "same as buyer" and fixed-gender badges.
5. **Review**: promo code, server price breakdown, online payment method, then **Pay**. `POST /checkout/orders` carries an `Idempotency-Key` that is saved before the request. A retry after a dropped connection replays the same order instead of creating a second one.
6. **Payment** (`/pay/:number`): the app asks for a single-use, 10-minute hand-off URL and opens it in Custom Tabs (Android) or an in-app Safari view (iOS). The existing Paymob/Fawaterak pages take the payment. When the app comes back to the foreground, it polls `GET /me/orders/{n}/payment-status`. The server is the only source of truth for whether an order is paid.

Resilience:
- The draft (step, quantities, buyer, attendees, idempotency key, order number) is kept in secure storage for 24 hours and restored on the next launch.
- An unpaid order shows a "Complete payment" banner on Home and a Pay now card on the order page.
- The Pay and place-order buttons ignore repeated taps while a request runs.

## Quality

```bash
flutter analyze
flutter test
```

Current result: `flutter analyze` clean, `flutter test` 52/52 passing (30 Phase 1, 22 checkout). Tests use a fake HTTP adapter, a fake payment browser and an in-memory draft store, so nothing touches the network.

**Device status: not device-tested.** No Android emulator or iOS simulator was available where Phase 2 was built. The screenshots under `docs/screenshots/` are from a web build in Chromium; they are not a substitute for device testing. Before release, check the following on real devices:
- Custom Tabs and ASWebAuthenticationSession / SFSafariViewController behaviour.
- Returning from the browser and the resume poll.
- The secure-storage draft surviving a process kill.
- Arabic RTL rendering.

## Structure
- `lib/src/core/`: config, network (Dio client, error mapping), secure token storage, redacting logger, formatting, locale, theme, router
- `lib/src/features/<feature>/{data,application,presentation}`: events, auth, account, checkout, splash, placeholders
- `lib/src/ui/`: design-system widgets
- `lib/l10n/`: English and Arabic strings (`flutter gen-l10n` runs automatically)
- `test/`: unit and widget tests with a fake HTTP adapter (no network)
- `docs/screenshots/`: screenshots of the running app (web build in Chromium against the local API with synthetic data; **not** emulator or simulator captures)

## Fonts and assets
Inter and Cairo are bundled under the SIL Open Font License (`assets/fonts/OFL-*.txt`). The logo is the website's own `public/images/logo-light.png`.
