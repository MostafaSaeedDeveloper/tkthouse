# 02 — Mobile architecture

## Principles
1. **Laravel stays the single backend.** The app holds no business rules for prices, availability, fees, QR visibility or ownership. It renders what the API returns.
2. **Additive and isolated.** The API lives in new files under `/api/v1`. The website's routes, sessions, checkout, payment, issuance and notification code are unchanged.
3. **Least privilege.** Customer tokens can never act as staff. No admin action is reachable from the API.
4. **Real native app.** Flutter (Android and iOS), not a WebView. The website is only a fallback for flows the app does not support yet (payment, password reset completion).

## System view

```
┌───────────────┐   HTTPS + Bearer (Sanctum)   ┌─────────────────────────────────────────────────┐
│ Flutter app   │ ───────────────────────────▶ │ Laravel                                          │
│ (Android/iOS) │  /api/v1/* JSON only         │  routes/api.php → Controllers/Api/V1             │
│ Riverpod      │                              │     → Requests/Api/V1 (validation)               │
│ GoRouter      │                              │     → Services/Mobile (token issue, registration,│
│ Dio           │                              │       ticket presentation)                       │
│ SecureStorage │                              │     → existing Models/Services (read-only)       │
└───────────────┘                              │  routes/web.php (website, unchanged)             │
        │  payment (Phase 2): opens Laravel    │  Paymob / Fawaterak (server-side only)           │
        └─────────── hosted payment URL ─────▶ └─────────────────────────────────────────────────┘
```

## Backend layout (as implemented)

| Path | Purpose |
|---|---|
| `routes/api.php` | All mobile routes, prefix `v1`, names `api.v1.*` |
| `app/Http/Controllers/Api/V1/` | `EventController`, `MeController`, `OrderController`, `TicketController`, `Auth/*` |
| `app/Http/Requests/Api/V1/` | `ApiFormRequest` base (JSON validation errors) plus one request per input |
| `app/Http/Resources/Api/V1/` | Response shapes (`EventSummaryResource`, `EventResource`, `TicketTypeResource`, `OrderResource`, `TicketResource`, `UserResource`, `Money`, ...) |
| `app/Http/Middleware/EnsureApiCustomer.php` | Requires a token with the `customer` ability; rejects staff and inactive accounts and revokes their token |
| `app/Http/ApiExceptionRenderer.php` | JSON error envelope for `api/*` only; the website's exception handling is untouched |
| `app/Services/Mobile/` | `MobileTokenIssuer`, `MobileRegistrationService`, `MobileTicketPresenter` |
| `config/mobile.php` | Token TTL, page sizes, registration OTP TTL and attempts |
| `config/sanctum.php` | `routes=false` (no CSRF-cookie route), `guard=[]` (a web session never authenticates the API), token prefix `tkt_` |

### Authentication model
- Laravel Sanctum personal access tokens: stored as SHA-256 hashes, one per device, with an expiry (default 90 days, `MOBILE_TOKEN_TTL_DAYS`) and the `customer` ability. The token name is `mobile:<device>`.
- **Separate from staff:** tokens are only issued to non-staff, active users, and `EnsureApiCustomer` re-checks this on every request, so a user who later becomes staff or is disabled loses API access immediately.
- **Separate from website sessions:** the Sanctum guard list is empty, so cookies never authenticate `/api`, and website login and logout are unaffected.
- **Throttling:** login 10/min per IP plus a per-account and per-IP limiter (5 failures), OTP request 6/min, register 5/min, forgot password 5/min, public reads 120/min, customer reads 120/min.
- OTP codes reuse `EmailOtpService` with the key `api:<challenge_id>` (48-char random), so a code is bound to the challenge that requested it.

### Error contract
Every `api/*` error is JSON: `{"message": "...", "code": "validation_failed", "errors": {...}}` with `Cache-Control: no-store`. Codes: `validation_failed`, `invalid_credentials`, `unauthenticated`, `forbidden`, `account_disabled`, `account_not_permitted`, `not_found`, `method_not_allowed`, `too_many_requests`, `email_taken`, `invalid_code`, `registration_expired`, `gone`, `server_error`. HTML is never returned. Server errors never include stack traces.

### Versioning
- The URL carries the major version (`/api/v1`). Additive changes (new fields, new endpoints) stay in v1, and clients must ignore unknown fields.
- Breaking changes go to `/api/v2`, with v1 kept alive for at least two app store release cycles. The app sends `X-Client: tkthouse-mobile`. A future `X-App-Version` header plus a `426 upgrade_required` response can force updates.

## Flutter layout

```
mobile/
  config/{development,staging,production}.json   # --dart-define-from-file; public URLs only
  lib/main.dart, lib/src/app.dart
  lib/src/core/      config, logging (redacting), network (ApiClient, ApiException, Paginated),
                     storage (SecureTokenStorage), format (Money, Dates), locale, theme, router, providers
  lib/src/features/  splash, events, auth, account, placeholders
                     each: data/ (models, repository) · application/ (controllers) · presentation/ (screens)
  lib/src/ui/        design system widgets
  lib/l10n/          app_en.arb, app_ar.arb (+ generated)
  test/              unit/, widget/, support/ (fake HTTP adapter, test app)
```

- **State:** Riverpod 3 (`Notifier`/`AsyncNotifier`, `FutureProvider.family`). Automatic retry is disabled, so failures show an explicit error state with a "Try again" button.
- **Routing:** GoRouter with a `StatefulShellRoute` (Home, Events, Tickets, Account tabs keep their own stacks). The redirect handles splash, protected routes (`/account/orders/*`, `/tickets/:id`) and the return location (`from`, in-app paths only). Deep links survive the splash.
- **Networking:** Dio with a bearer and `Accept-Language` interceptor. A 401 on an authenticated request clears the stored token and returns the user to the signed-out state with "session expired".
- **Secure storage:** `flutter_secure_storage` (Keychain `first_unlock_this_device`; Android encrypted storage). The token is never written to plain preferences or logs.
- **Logging:** `AppLogger` redacts tokens, passwords, codes, challenge IDs, QR payloads and ticket numbers, and is silent in release builds.
- **Config:** the HTTPS base URL is required outside development. No keys or secrets are compiled in.
