#!/usr/bin/env bash
# Starts the REAL Laravel app on this machine for the mobile real-API tests, fully isolated:
#   - a brand-new SQLite database in a temp folder (never the .env database, never production)
#   - synthetic data only (MobileStagingSeeder refuses to run against non-synthetic users)
#   - the built-in fake payment gateway; live gateways off
#   - mail to the log, queue run inline, push off, no WhatsApp
# Usage: mobile/tool/real_api/serve_local_api.sh [port]   (run from anywhere; Ctrl-C stops it)
set -euo pipefail
PORT="${1:-8000}"
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
WORK="${REAL_API_WORKDIR:-$(mktemp -d)}"
mkdir -p "$WORK"
DB="$WORK/real_api.sqlite"
rm -f "$DB" && touch "$DB"

# APP_URL is what payment links point at: use REAL_API_PUBLIC_URL=http://10.0.2.2:$PORT for an Android emulator.
export APP_ENV=local APP_DEBUG=false APP_URL="${REAL_API_PUBLIC_URL:-http://127.0.0.1:$PORT}"
export APP_KEY="${APP_KEY:-base64:$(head -c 32 /dev/urandom | base64)}"
export DB_CONNECTION=sqlite DB_DATABASE="$DB" DB_URL=
export CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=sync
export MAIL_MAILER=log LOG_CHANNEL=single
export PAYMENTS_FAKE_ENABLED=true PAYMENTS_LIVE_GATEWAYS=false
export MOBILE_CHECKOUT_ENABLED=true
export PUSH_ENABLED=false PUSH_ALLOWED_EMAILS=none
export NOTIFY_WHATSAPP_ENABLED=false NOTIFY_PHONE_ALLOWLIST=none NOTIFY_MAIL_ALLOWLIST=@example.test
export TICKET_QR_RENDERER=local

cd "$ROOT"
php artisan config:clear >/dev/null
php artisan migrate --force --no-interaction >/dev/null
php artisan db:seed --class=MobileStagingSeeder --force --no-interaction
echo "Real API (isolated, synthetic) on http://127.0.0.1:$PORT/api/v1 — database $DB"
exec php artisan serve --host=0.0.0.0 --port="$PORT" --no-reload
