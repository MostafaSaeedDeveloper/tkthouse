# Rollback plan

**Rule:** no rollback may bring back number-based ticket downloads (`/t/{n}` → PDF), the external QR renderer, or
admission of staff-canceled tickets. Those are the vulnerabilities. Every option below keeps them closed.

## Options, from least to most invasive

| Problem after deploy | Do this | Keeps closed |
|---|---|---|
| Anonymous grant downloads misbehave (errors, abuse, a leaked link spreading) | Set `TICKET_GRANT_DOWNLOADS_ENABLED=false`, then `php artisan config:cache`. Owners (signed in) and admins keep access. Old links still show the recovery page. Grants are not used up while paused. | S2, S3, S6 |
| One ticket's links leaked | `php artisan tickets:revoke-links <number>` | all |
| Recovery mails are slow or block requests | `TICKET_ACCESS_MAIL_DELIVERY=queue`, with a queue worker running | all |
| Secure QR (S1) causes door problems, if it was enabled later | `TICKET_SECURE_QR_PAYLOAD=false` (new tickets go back to number payloads; `TKH-` tickets already issued still scan). Turn `TICKET_SCANNER_STRICT=false` first if it is on. | S2, S3, S6 |
| The vendored scanner library fails on a door device | Not expected: it is the same 2.3.9 the live page already loads from unpkg. If it happens: keep the file, check the SRI hash matches (`public/vendor/html5-qrcode/README.md`), and hard-refresh the device. Manual ticket-number entry keeps working. **Do not** switch back to the unpinned unpkg URL. If an older version is needed, vendor that exact version with a new SRI hash. | all |
| Scanner refuses a ticket that should be admitted (canceled by mistake) | An admin opens the ticket in the dashboard and sets "Not checked in". The scanner then admits it. Do not roll back the rule. | all |
| Severe failure in the new code (500s on ticket pages) | **Code rollback with a safety patch**, below | S2 (downloads off) |

## Code rollback (last resort)

Reverting to the previous release would re-open S2 and S3. So:

1. Put the site on the previous commit (noted in runbook §3.6), **plus** a one-line block of the vulnerable routes in
   the web server, so `/t/*` and `/tickets/public/*` never reach PHP. For example, nginx:
   ```nginx
   location ~ ^/(t|tickets/public)/ { return 410; }
   ```
   Customers then download only from their account; staff send tickets from the dashboard.
2. `php artisan config:cache && php artisan route:cache && php artisan view:clear`.
3. **Database:** leave `ticket_download_grants` in place. It is unused by the old code and harmless.
   `migrate:rollback` is not needed. If it is ever run, it only drops that table.
4. External QR rendering returns with the old code. Treat this as an incident and redeploy the fix as soon as
   possible.
5. The old code admits staff-canceled tickets again: tell the door team to refuse any ticket the scanner shows as
   "Canceled".

## What is never rolled back

- Grants already issued are not "un-hashed", and no token is ever logged.
- QR payloads of issued tickets: this hotfix never changed them, so there is nothing to restore.
- `scan_logs` history: append-only, untouched.
