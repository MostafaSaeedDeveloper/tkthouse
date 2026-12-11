# TKT House — Staging API release package: runbook

This package is the Laravel application (website + Mobile API `/api/v1`) built from one git commit, for an
**isolated staging environment only**. Building it deploys nothing. Deploying it needs the owner's authorization and a
staging server that already exists. **Never install it on the production server and never point it at the production
database, storage, Redis, mail or payment accounts.**

## 0. Before you start (all required)

- [ ] Written go-ahead from the owner for this staging deployment.
- [ ] A **separate** server/container and hostname, e.g. `staging-api.<domain>`, with HTTPS (valid certificate).
- [ ] A **new, empty** database (e.g. `tkthouse_staging`) and DB user with rights on that database only.
- [ ] No copy of production data anywhere (no dumps, no `*.sql` imports, no production `storage/`).
- [ ] PHP 8.3 with the extensions the app uses (pdo_mysql, mbstring, intl, gd, zip, bcmath, curl, openssl).

## 1. Verify the package

```bash
sha256sum -c tkthouse-api-staging-<sha>.tar.gz.sha256
tar -xzf tkthouse-api-staging-<sha>.tar.gz
cat tkthouse-api-staging-<sha>/PACKAGE_MANIFEST.txt     # commit, build time, "STAGING ONLY"
```

## 2. Configure (no secrets in the package)

```bash
cd tkthouse-api-staging-<sha>
cp .env.staging.example .env            # fill in the <placeholders>; keep every safety value as it is
php artisan key:generate                # a NEW key, never production's
php artisan package:discover
```

Must stay as in the template: `APP_ENV=staging`, `APP_DEBUG=false`, `MAIL_MAILER=log`, `NOTIFY_*` blocks,
`PAYMENTS_FAKE_ENABLED=true`, `PAYMENTS_LIVE_GATEWAYS=false`, `PAYMENTS_REFUNDS_LIVE=false`, empty gateway keys
(sandbox keys only, never live), staging cache/session/Redis prefixes, `MOBILE_CHECKOUT_ENABLED=true`.

## 3. Preflight — STOP if it fails

```bash
STAGING_EXPECTED_DB=tkthouse_staging \
PRODUCTION_DB_HOST=<prod db host> PRODUCTION_DB_DATABASE=<prod db name> \
PRODUCTION_STORAGE_PATH=<prod storage path> PRODUCTION_REDIS_HOST=<prod redis host> \
php deploy/staging/preflight.php            # add STAGING_PAYMENT_MODE=sandbox for a gateway sandbox run
```

Read-only; opens no connection. The `PRODUCTION_*` fingerprints are optional but strongly recommended: with them the
preflight can prove staging does not share production's database, storage or Redis. It refuses to continue when:

- `APP_ENV` is not `staging`, debug is on, the URL is not HTTPS, or the URL/session domain is a production domain
  (`tkthouse.com`, `www.`, `api.`, or any `*.tkthouse.com` without "staging");
- the database is not the expected one, its name lacks "staging" or looks like production, or it matches the production
  fingerprint;
- cache prefix, session cookie, Redis prefix or queue are not staging-specific, or Redis is production's;
- a storage disk is a bucket without "staging" in its name or lies inside production's storage path;
- mail is not `log`/`array`, WhatsApp is on, the allowlists are missing, or push is on without an allowlist;
- **fake mode:** any Paymob or Fawaterak credential is present, the fake gateway is off or live gateway code is on;
  **sandbox mode:** a Paymob key is not a test key, Fawaterak does not point at its staging API, or Paymob HMAC is not enforced;
- live refunds are on.

The checks are in `app/Support/Staging/StagingPreflight.php` and tested by `tests/Feature/StagingPreflightTest.php`.

## 4. Database (staging database only)

```bash
php artisan migrate --force
php artisan db:seed --class=MobileStagingSeeder --force
```

`MobileStagingSeeder` creates synthetic events, tickets, the fake card/wallet methods, the QA user `qa.customer@example.test`, promo `STAGING10` and one
paid order. It refuses production, real mail, live gateways and any non-`@example.test` user.

## 5. Optimize, permissions, web server

```bash
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
chown -R www-data:www-data storage bootstrap/cache
```

Point the web server's document root at `public/`. Run a queue worker for the staging queue only
(`php artisan queue:work --queue=default`), and the scheduler if needed (`* * * * * php artisan schedule:run`).

## 6. Smoke test

```bash
deploy/staging/smoke.sh https://staging-api.<domain>
```

Read-only except one sign-in/sign-out of the synthetic QA user. It refuses `tkthouse.com` URLs that do not contain
"staging".

## 7. Connect the app

Set the repository variable `STAGING_API_BASE_URL=https://staging-api.<domain>/api/v1` (and `STAGING_WEBSITE_URL`) →
the "Mobile (Android)" workflow builds the **staging APK** artifact. Then run the device QA checklist in
`docs/mobile/10-native-builds-and-staging.md` with the fake gateway; Paymob/Fawaterak **sandbox** runs come after that.

## Rollback

Keep the previous release directory; switch the symlink/document root back and `php artisan config:cache`. Staging
data is synthetic: `php artisan migrate:fresh --seed --seeder=MobileStagingSeeder` on the **staging** database resets it
(never run this anywhere else).
