# Website release package: account deletion page (`/account/delete`) and its dependencies

**Status: prepared, NOT deployed.** `https://tkthouse.com/account/delete` is **not live** until this release is approved, deployed and checked with the verification steps below. Google Play's "delete account URL" field and the store listings must not point to it before then.

## 1. Why the release cannot be smaller than the branch

The deletion page uses `AccountDeletionService`. When a request is accepted, that service:
- revokes app tokens (Sanctum `personal_access_tokens`);
- removes push devices (`mobile_devices`);
- records the request and its history (`account_deletion_requests`, `account_deletion_request_events`);
- freezes the account through `AccountFreeze`, which is enforced in the website checkout, the profile pages and the Mobile API.

These pieces came in across several commits of this branch and share models and middleware. Cherry-picking a subset onto `main` would ship code paths that have never been tested in that combination. **The release unit is therefore this branch at one reviewed commit.** Features that are not wanted yet stay **off** by configuration (section 4).

The branch also contains **live-behaviour changes that need their own approval**. They are listed in section 3 so the owner can approve them explicitly, or ask for them to be held back. Holding them back means a separate branch and a separate test run.

## 2. Contents

| Kind | Items |
|---|---|
| Migrations (all **additive**: new tables and columns, no drops or renames of existing data) | `2026_12_27_000001_create_personal_access_tokens_table`, `2026_12_28_000001_create_mobile_checkout_requests_table`, `2026_12_29_000001_create_mobile_account_and_push_tables` (includes `account_deletion_requests`), `2026_12_30_000001_extend_account_deletion_requests` (adds permissions `account-deletions.view` / `.process`, granted to the `admin` role), `2026_12_31_000001_create_ticket_download_grants_table` |
| Public routes | `GET/POST /account/delete` (+ `/confirm`, `/restart`), EN and AR, in `routes/mobile-web.php` (loaded by `bootstrap/app.php`) |
| Admin | Customers → Deletion requests (permission-gated) |
| Mail (queued) | `AccountDeletionCodeMail`, `AccountDeletionMail` (received / status updates), `TicketAccessLinksMail` (S2 recovery) |
| Scheduler | `account-deletions:remind` daily at 09:15 (`routes/console.php`); existing payment and expiry jobs unchanged |
| Config | `config/account_deletion.php`: `ACCOUNT_DELETION_HANDLING_DAYS` (default 30, **POLICY**), `ACCOUNT_DELETION_PUBLIC_DAYS` (unset = no promise shown, **POLICY**), `ACCOUNT_DELETION_MAIL_QUEUE` (default `default`) |
| Tests | `AccountDeletionPageTest` (9), `AccountDeletionWorkflowTest` (15), `AccountFreezeTest` (7); all pass locally and in CI (`Laravel API regression`) |

## 3. Production behaviour changes in the same release (each needs explicit approval)

| Change | Effect on the live site | Reference |
|---|---|---|
| S2 ticket links | `/t/{n}` and old signed `/tickets/public/…` links no longer return PDFs; they open a recovery page. Guest confirmation and WhatsApp use expiring grants. | `docs/mobile/12-security-findings.md` §1.1–1.5 |
| S3 local QR | QR images are drawn on the server instead of `api.qrserver.com`. Same payload, same scan. | same |
| Ticket-access pages | No Google/Meta tags on the recovery and grant-error pages | `front/layout/app.blade.php` |
| Account freeze | Customers with an open deletion request cannot order or change their details | `AccountFreezeTest` |
| Mobile API `/api/v1` | Present but inert for checkout: `MOBILE_CHECKOUT_ENABLED=false` (default); push off (`PUSH_ENABLED=false`) | `config/mobile.php`, `config/push.php` |

## 4. Production `.env` additions (values to be decided by the owner)

```
ACCOUNT_DELETION_HANDLING_DAYS=30         # POLICY: internal handling target
# ACCOUNT_DELETION_PUBLIC_DAYS=           # POLICY: leave unset until legal approves a public promise
ACCOUNT_DELETION_MAIL_QUEUE=default
MOBILE_CHECKOUT_ENABLED=false             # keep off until the app launches
PUSH_ENABLED=false
TICKET_SECURE_QR_PAYLOAD=false            # S1 switches stay off (separate approval)
TICKET_SCANNER_STRICT=false
```

No new secrets are required for the deletion page.

## 5. Deployment steps (only after written approval; none has been done)

1. Take a database backup. Confirm the restore procedure.
2. Deploy the approved commit. `composer install --no-dev --optimize-autoloader`.
3. `php artisan migrate --force`. Additive only: review the `--pretend` output first.
4. `php artisan config:cache route:cache view:cache`.
5. Make sure a queue worker runs (`php artisan queue:work`). Deletion codes and recovery links are queued mail.
6. Make sure the scheduler runs (`* * * * * php artisan schedule:run`).
7. Grant `account-deletions.view` / `.process` to the staff who handle requests (the `admin` role already has them).

## 6. Verification after deployment (synthetic account only)

1. Open `https://tkthouse.com/account/delete` and `?lang=ar` signed out. The form shows. No PHP error; HTTPS is valid.
2. With a **staff-owned test mailbox** (not a customer's): request a code, receive it, confirm. A request appears in the admin list; the account is frozen.
3. The admin closes the test request ("rejected", reason "test"). The account is unfrozen.
4. `/t/<a test ticket number>` shows the recovery page. No PDF.
5. One real scan of a test ticket with the scanner device.
6. Only then: put the URL into Play Console → Data safety → "Delete account URL", and into the app listing texts.

## 7. Rollback

- Redeploy the previous release. The new tables stay; old code ignores them. **Do not drop them:** open deletion requests are recorded there.
- If the release is reverted, the deletion URL stops working. Remove it from the store listing until it is back.
- Never roll back S2 to serving PDFs by ticket number (see doc 12 §1.5).
