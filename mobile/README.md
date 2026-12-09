# TKT House — customer mobile app (Flutter)

Native Android and iOS app for TKT House customers. It talks only to the Laravel API at `/api/v1` (see `../docs/mobile/`). Phase 1 covers events, sign-in/registration and read-only orders and tickets. Checkout and notifications are clearly marked placeholders.

## Requirements
- Flutter **3.50.x** stable (Dart 3.14). Material comes from the `material_ui` package.
- Android Studio / Xcode for device builds.

## Run

```bash
flutter pub get
flutter run --dart-define-from-file=config/development.json
```

`config/*.json` hold **public** values only (`APP_ENV`, `API_BASE_URL`, `WEBSITE_URL`). Non-development builds require HTTPS. No keys, secrets or signing material live in this repo.

| File | API |
|---|---|
| `config/development.json` | `http://10.0.2.2:8000/api/v1` (Laravel on your machine, seen from the Android emulator; use `127.0.0.1` for the iOS simulator) |
| `config/staging.json` | staging URL (fill in when staging exists) |
| `config/production.json` | `https://tkthouse.com/api/v1` |

Local backend: `php artisan serve` in the Laravel repo, with a **separate local database and synthetic data**, `MAIL_MAILER=log`, and no gateway keys.

## Quality

```bash
flutter analyze
flutter test
```

## Structure
- `lib/src/core/`: config, network (Dio client, error mapping), secure token storage, redacting logger, formatting, locale, theme, router
- `lib/src/features/<feature>/{data,application,presentation}`: events, auth, account, splash, placeholders
- `lib/src/ui/`: design-system widgets
- `lib/l10n/`: English and Arabic strings (`flutter gen-l10n` runs automatically)
- `test/`: unit and widget tests with a fake HTTP adapter (no network)
- `docs/screenshots/`: screenshots of the running app (web build in Chromium against the local API with synthetic data; **not** emulator or simulator captures)

## Fonts and assets
Inter and Cairo are bundled under the SIL Open Font License (`assets/fonts/OFL-*.txt`). The logo is the website's own `public/images/logo-light.png`.
