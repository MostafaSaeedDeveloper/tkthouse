#!/usr/bin/env bash
# Reproducible Android builds. Usage:
#   tool/build_android.sh dev       # debug APK, local Laravel at http://10.0.2.2:8000 (emulator) — config/development.json
#   tool/build_android.sh demo      # release APK, OFFLINE demo (no server), debug-signed, for installing on a phone
#   tool/build_android.sh staging   # release APK against the staging API in config/staging.json (must be filled in)
#   tool/build_android.sh prod      # release App Bundle (AAB) for Google Play — needs the upload key (see docs)
# Refuses to build when the environment file is missing a URL, points a phone build at localhost/plain http,
# or (prod) when no upload key is configured. Nothing here deploys or uploads anything.
set -euo pipefail
cd "$(dirname "$0")/.."

flavor="${1:-}"
case "$flavor" in
  dev)     config=config/development.json; cmd=(apk --debug) ;;
  demo)    config=config/demo.json;        cmd=(apk --release) ;;
  staging) config=config/staging.json;     cmd=(apk --release) ;;
  prod)    config=config/production.json;  cmd=(appbundle --release) ;;
  *) echo "usage: $0 dev|demo|staging|prod" >&2; exit 2 ;;
esac

python3 - "$flavor" "$config" <<'PY'
import json, sys
from urllib.parse import urlparse
flavor, path = sys.argv[1], sys.argv[2]
cfg = json.load(open(path))
api = (cfg.get("API_BASE_URL") or "").strip()
expected = {"dev": "development", "demo": "demo", "staging": "staging", "prod": "production"}[flavor]
if cfg.get("APP_ENV") != expected:
    sys.exit(f"{path}: APP_ENV must be '{expected}'")
if not api:
    sys.exit(f"{path}: API_BASE_URL is empty. Ask for the staging API address and put it there (see docs/mobile/10-native-builds-and-staging.md). Not building.")
u = urlparse(api)
if flavor != "dev":
    if u.scheme != "https":
        sys.exit(f"{path}: API_BASE_URL must be https for a {flavor} build.")
    local = {"localhost", "127.0.0.1", "10.0.2.2", "0.0.0.0", "::1"}
    if u.hostname in local or (flavor != "demo" and u.hostname.endswith(".invalid")):
        sys.exit(f"{path}: {u.hostname} is not reachable from a phone.")
    def prod_host(h):
        h = (h or "").lower()
        return h == "tkthouse.com" or (h.endswith(".tkthouse.com") and "staging" not in h)
    if flavor == "staging" and (prod_host(u.hostname) or prod_host(urlparse(cfg.get("WEBSITE_URL") or "").hostname)):
        sys.exit(f"{path}: a staging build must not point at the production site ({u.hostname}).")
    if flavor == "demo" and u.hostname != "demo.invalid":
        sys.exit(f"{path}: the offline demo must not point at a server.")
print(f"config ok: {flavor} → {api}")
PY

if [[ "$flavor" == prod ]]; then
  if [[ ! -f android/key.properties && -z "${TKT_UPLOAD_STORE_FILE:-}" ]]; then
    echo "prod: no upload key (android/key.properties or TKT_UPLOAD_* env). Not building an unsigned/debug-signed store bundle." >&2
    exit 3
  fi
fi

flutter build "${cmd[@]}" --flavor "$flavor" --dart-define-from-file="$config"
