# 11 · Feature parity matrix (website ⇄ mobile API ⇄ Flutter app)

The Laravel website is the source of truth. The app never calculates prices, fees, discounts, availability, payment state or ticket validity. It shows what the API returns, and the API calls the same services as the website (`OrderPlacementService`, the payment gateways, `TicketIssuanceService`, `EmailOtpService`, the pricing code).

Status columns use these levels and nothing stronger. The per-platform summary for the core customer journey (Android / iOS / real API / sandbox / staging / production in separate columns) is in `docs/store-compliance/FINAL_RELEASE_READINESS.md` §2.

| Level | Meaning |
|---|---|
| **Code-complete** | Implemented with automated tests: Laravel feature tests and/or Flutter unit/widget tests with fakes. |
| **Real-API verified** | The Flutter client ran against this branch's real Laravel, using a throwaway SQLite DB, synthetic data and the **fake** gateway. Either `test/real_api` locally (9/9) or the CI `real-api` job. |
| **Device verified** | Ran on the Android emulator or the iOS Simulator in CI. Phone-free. |
| **Staging verified** | **Nothing yet.** There is no staging host (see `10` §6). |
| **Production ready** | **Nothing yet.** Every item below still needs the staging run, sandbox payments, store signing and approval. |

## Public browsing

| Website feature | Website route | Mobile API | App | Status |
|---|---|---|---|---|
| Home / featured events | `GET /` | `GET /events/featured` | Home | Code-complete, real-API verified, device verified (demo) |
| Event list, search, filters | `GET /events` | `GET /events` (search, filters, page) | Events | Code-complete, real-API verified |
| Event details, ticket types, prices, sold-out, sale windows | `GET /events/{slug}` | `GET /events/{slug}` | Event Details with ticket selection | Code-complete, real-API verified |
| Locations filter | `GET /events` | `GET /events/locations` | Filter | Code-complete |
| About, contact form, terms, privacy, cookie, refund/cancellation rules | `/about`, `/contact`, `/terms-and-conditions` (`#refunds`), `/privacy-policy` | – | Account → Support: Contact us, Refunds & cancellations, Privacy policy, Terms | Code-complete, widget-tested (links only; no native contact form, by design). The `#refunds` anchor is a one-attribute website change, not deployed. |
| Affiliate links `/ref/{code}` | `GET /ref/{code}` | – | Not supported | **Gap (by design).** Affiliate links open in the browser, so attribution stays on the website. |

## Authentication

| Website feature | Mobile API | App | Status |
|---|---|---|---|
| Password login (e-mail or username) | `POST /auth/login` | Sign in | Code-complete, real-API verified |
| E-mail code (OTP) login, which releases guest orders | `POST /auth/otp/request`, `/verify` | Sign in with code | Code-complete |
| Register with e-mail verification | `POST /auth/register`, `/register/verify` | Create account | Code-complete |
| Forgot password | `POST /auth/password/forgot` (website reset link) | Forgot password | Code-complete. The reset itself is completed on the website. |
| Logout; sessions/devices | `POST /auth/logout`, `/logout-all`, `GET`/`DELETE /auth/tokens` | Account → Devices | Code-complete, real-API verified (token revoked after logout) |
| Staff and disabled accounts refused | All auth endpoints | Error message | Code-complete |

## Booking and payment

| Website feature | Mobile API | App | Status |
|---|---|---|---|
| Ticket selection, couples, max per order | `GET /events/{slug}/ticket-types`, `POST /checkout/quote` | Event Details → Checkout | Code-complete, real-API verified |
| Promo codes | `POST /checkout/quote` (`promo_code`) | Promo field | Code-complete, real-API verified (`STAGING10`, invalid code) |
| Service fees, timed discounts | Server quote | Summary | Code-complete, real-API verified |
| Guest checkout with e-mail code | `POST /checkout/buyer` | Buyer step | Code-complete |
| Attendee details (name, e-mail, phone, gender, social profile) and website validation | `POST /checkout/orders` | Attendees step | Code-complete, real-API verified. Parity tests check the rules match the website's. |
| Approval-required events | `await_approval` | Pending approval screen | Code-complete |
| Order placement (`OrderPlacementService`, origin `mobile_app`), idempotency | `POST /checkout/orders` + `Idempotency-Key` | Saves the key before sending | Code-complete, real-API verified (replay returns the same order) |
| Payment: Paymob, Fawaterak | `POST /me/orders/{n}/payment-session` → signed single-use hand-off → the website's own payment page | Native in-app browser | Code-complete. **Fake gateway only.** **Sandbox not run.** Needs credentials and a staging host. |
| Payment status (never inferred from the browser) | `GET /me/orders/{n}/payment-status` | Status poll on resume | Code-complete, real-API verified (failed → payable; paid → tickets) |
| Manual payment methods (bank transfer, etc.) | Not offered | – | **Gap (by design, v1).** Website only. |
| Change e-mail on the confirmation page | – | – | **Gap.** Use Account → Change e-mail. |

## Orders and tickets

| Website feature | Mobile API | App | Status |
|---|---|---|---|
| My orders, order details | `GET /me/orders`, `/me/orders/{n}` | Orders | Code-complete, real-API verified (other customers' orders → 404) |
| Invoice PDF | `GET /me/orders/{n}/invoice` (the website's invoice view) | Order → Invoice (share sheet) | Code-complete, real-API verified (`%PDF`) |
| My tickets | `GET /me/tickets`, `/me/tickets/{uuid}` | Tickets | Code-complete, real-API verified |
| QR code | `qr_payload` = the same payload the scanner reads (`IssuedTicket::qrPayload()`) | On-device QR, brightness boost | Code-complete, real-API verified. The scanner protocol is unchanged. |
| Ticket PDF | `GET /me/tickets/{uuid}/pdf` (token protected) | Ticket → PDF | Code-complete, real-API verified |
| Apple/Google Wallet pass | `GET /tickets/{uuid}/wallet` (website session) | Not in the app | **Gap.** Needs a token-auth wallet endpoint and pass-signing certificates on the server. Post-launch item. |
| Public `/t/{n}` short link | – | Not used by the app | See security finding S2 (`12`). |

## Account

| Website feature | Mobile API | App | Status |
|---|---|---|---|
| Profile (name, phone) | `GET`/`PATCH /me` | Profile | Code-complete |
| Change e-mail with a code | `POST /me/email`, `/me/email/confirm` | Profile → Change e-mail | Code-complete |
| Set / change password | `POST /me/password` (current password, or a recent e-mail-code sign-in, matching the website's `otp_verified_at` rule) | Profile → Password | Code-complete |
| Account deletion | App: `POST`/`GET /me/deletion-request`. Web: public page **`/account/delete`** (e-mail code, no app or sign-in needed, EN/AR). Both record one request, sign out everywhere and e-mail the customer; staff review and complete it in Customers → Deletion requests (see `14`). | Profile → Delete account (confirmation, request status) | Code-complete. Tested (`AccountDeletionWorkflowTest` 15, `AccountDeletionPageTest` 9, `AccountFreezeTest` 7, Flutter widget tests). While a request is open the account is read-only on the website and in the API (`14` §5). **Not deployed.** |
| Notification preferences | `GET`/`PUT /me/notification-preferences` | Notification settings | Code-complete |
| Push device registration | `POST`/`DELETE /me/devices` | Automatic once push is on | Code-complete. **No real FCM send yet** (needs a Firebase project). |
| Notification inbox | – (planned in OpenAPI) | – | **Not built.** Push only. |

## Notifications (server side)

| Trigger | Website today | Mobile push | Status |
|---|---|---|---|
| Order paid / approved / rejected / canceled / refunded | E-mail, WhatsApp | `CustomerPushNotifier::orderStatusChanged` | Code-complete with a fake FCM client. Off by default. |
| Tickets issued | E-mail | `NotifyTicketsReady` job | Code-complete (fake FCM) |
| Event date/time/venue changed | – | `MobileEventObserver` | Code-complete (fake FCM) |
| Event reminder (24 h) | – | `mobile:event-reminders`, hourly | Code-complete (fake FCM) |

## Explicitly out of scope for the app

Admin, scanner, check-in, guest lists, refunds administration, reports and affiliates. These are staff tools and stay on the website. The API refuses staff accounts.
