#!/usr/bin/env bash
# Post-deploy smoke test for the STAGING Mobile API. Read-only except one sign-in with the synthetic QA user
# (creates a Sanctum token, then signs it out). Never places an order or starts a payment.
#   deploy/staging/smoke.sh https://staging-api.example.com
set -euo pipefail
base="${1:?usage: smoke.sh https://<staging-host>}"; api="${base%/}/api/v1"
case "$base" in *tkthouse.com*) [[ "$base" == *staging* ]] || { echo "Refusing: looks like production ($base)"; exit 2; };; esac
pass=0; fail=0
check() { if [ "$2" = "$3" ]; then echo "  ok   $1"; pass=$((pass+1)); else echo "  FAIL $1 (got $2, want $3)"; fail=$((fail+1)); fi; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
j='-H Accept:application/json'

check "HTTPS certificate valid, events list" "$(code $j "$api/events")" 200
check "featured events" "$(code $j "$api/events/featured")" 200
check "account requires sign-in" "$(code $j "$api/me")" 401
check "checkout payment methods require sign-in" "$(code $j "$api/checkout/payment-methods?event=x")" 401
token=$(curl -s $j -H 'Content-Type: application/json' -d '{"login":"qa.customer@example.test","password":"'"${QA_PASSWORD:-StagingDemo123!}"'","device_name":"smoke"}' "$api/auth/login" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["data"]["token"] ?? "";')
check "synthetic QA user can sign in" "$([ -n "$token" ] && echo yes || echo no)" yes
if [ -n "$token" ]; then
  check "me with token" "$(code $j -H "Authorization: Bearer $token" "$api/me")" 200
  check "my tickets" "$(code $j -H "Authorization: Bearer $token" "$api/me/tickets")" 200
  code $j -X POST -H "Authorization: Bearer $token" "$api/auth/logout" >/dev/null
fi
echo "passed $pass, failed $fail"; [ "$fail" -eq 0 ]
