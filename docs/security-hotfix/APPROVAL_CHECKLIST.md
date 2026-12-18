# Approval checklist

Nothing below has been done in production. Tick each item only after it has really happened.

## Review
- [ ] Owner has read `SECURITY_FINDINGS.md` and `COMPATIBILITY_MATRIX.md`
- [ ] Owner accepts the customer-facing changes (runbook §8): old links → recovery page; links expire; staff-canceled tickets refused at the door
- [ ] Owner accepts the support script (`SUPPORT_SCRIPT.md`)
- [ ] Code review of the Draft PR (diff vs `main` only; no mobile code)
- [ ] CI green on the PR head (see `TEST_RESULTS.md` §6)

## Before deployment
- [ ] Staging host exists, isolated from production (own DB, mail to a test inbox or log, no real WhatsApp)
- [ ] Staging: runbook §5 checks 1–11 pass with synthetic tickets
- [ ] Staging: scanner tested on the **real door phones and browsers** (camera, permission prompt, torch if used, manual entry)
- [ ] Production server has PHP GD (`php -m | grep -i gd`)
- [ ] Database backup taken and a restore tested
- [ ] Deployment window outside any event's door time
- [ ] Person on call for the first door after deploy

## Deployment (each needs explicit "go")
- [ ] **Approve:** merge the hotfix PR into `main`
- [ ] **Approve:** `composer install` + `php artisan migrate --force` (creates `ticket_download_grants`)
- [ ] **Approve:** deploy and cache refresh
- [ ] Smoke tests 1–11 pass in production with staff-owned test tickets
- [ ] 72-hour monitoring (runbook §7) without blocking issues

## Later, separately approved
- [ ] `TICKET_SECURE_QR_PAYLOAD=true` (after every door device scans a `TKH-` ticket on staging)
- [ ] `TICKET_SCANNER_STRICT=true`
- [ ] Mobile staff scanner (PR #176), which depends on `TicketCheckIn` from this hotfix being live

## Explicitly NOT approved by this document
- Changing existing QR payloads, issuing replacements, revoking customers' tickets
- Enabling either S1 switch at deploy time
- Any payment, checkout, pricing or refund change (this hotfix contains none)
