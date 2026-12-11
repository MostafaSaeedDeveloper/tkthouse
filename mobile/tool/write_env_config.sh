#!/usr/bin/env bash
# Writes config/<env>.json for CI from repository VARIABLES (never secrets, never guessed).
#   staging → STAGING_API_BASE_URL (+ optional STAGING_WEBSITE_URL)
#   production → the committed config/production.json is used as is.
set -euo pipefail
cd "$(dirname "$0")/.."
case "${1:-}" in
  staging)
    : "${STAGING_API_BASE_URL:?STAGING_API_BASE_URL is not set: refusing to build a staging app without a staging server}"
    python3 - <<'PY'
import json, os
api = os.environ["STAGING_API_BASE_URL"].rstrip("/")
web = os.environ.get("STAGING_WEBSITE_URL") or api.rsplit("/api/", 1)[0]
from urllib.parse import urlparse
for url in (api, web):
    h = (urlparse(url).hostname or "").lower()
    if h == "tkthouse.com" or (h.endswith(".tkthouse.com") and "staging" not in h):
        raise SystemExit(f"Refusing: {url} is the production site, not staging.")
json.dump({"APP_ENV": "staging", "API_BASE_URL": api, "WEBSITE_URL": web}, open("config/staging.json", "w"))
PY
    ;;
  production) test -f config/production.json ;;
  *) echo "usage: $0 staging|production" >&2; exit 2 ;;
esac
