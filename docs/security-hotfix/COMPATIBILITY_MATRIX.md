# Compatibility matrix

✅ works as before · 🔁 changed on purpose · ⛔ refused (the fix) · 🧪 = covered by an automated test.

## Customers and links

| Who / what | Before (`main`) | After this hotfix | Test |
|---|---|---|---|
| Signed-in owner opens `/tickets/{uuid}`, downloads PDF, wallet | ✅ | ✅ (+ no-store) | 🧪 `TicketAccessSecurityTest::test_s2_owner…`, `CustomerPortalTest` |
| Another signed-in customer on the same URL | 403 | 403 | 🧪 |
| Anyone opening `/t/{number}` | PDF of that ticket | 🔁 recovery page, **no PDF** | 🧪 `…legacy_number_links_never_return_a_pdf` |
| Old signed `/tickets/public/{n}/download?signature=…` (WhatsApp, guest confirmation) | PDF | 🔁 recovery page | 🧪 |
| Customer with an old link who wants the ticket | — | "E-mail me this ticket" → link to the holder's and buyer's e-mail on file → PDF | 🧪 + browser check |
| Guest buyer on the confirmation page | Signed 1-hour number URLs | 🔁 grant URLs (24 h, reused on refresh) | 🧪 `…guest_checkout_browser_gets_working_grants…` |
| Ticket e-mails (order / holder) | QR from qrserver | 🔁 QR drawn locally, same payload | 🧪 `…every_qr_is_a_local_image…` |
| WhatsApp ticket | Document via signed URL / text with `/t/{n}` | 🔁 document via `whatsapp_fetch` grant, else in-process PDF; text fallback with a `whatsapp` grant link | 🧪 `…whatsapp_uses_grants…` |
| Refunded or staff-canceled ticket | PDF via `/t/` (staff-canceled) | ⛔ no grant works; recovery skips it | 🧪 `…grants_stop_working…` |
| Expired / used-up / revoked / guessed grant | n/a | ⛔ 410 page | 🧪 |
| Previously issued tickets and their QR codes | valid | ✅ **valid and unchanged** | 🧪 `TicketSecuritySwitchesTest::test_defaults…` |

## Scanner

| Scan | Before | After | Test |
|---|---|---|---|
| Valid ticket, number QR (all existing tickets) | admitted | ✅ admitted | 🧪 + browser (camera) |
| Number inside a URL (`…/t/123…`) | found | ✅ found | 🧪 |
| Old ticket without `qr_payload` | found by number | ✅ | 🧪 |
| Already checked in | refused | ✅ refused | 🧪 + browser |
| Two devices at once | row lock | ✅ exactly one admission (8-process race on MariaDB) | 🧪 `Mysql\ScannerConcurrencyMysqlTest` |
| Refunded | refused | ✅ refused | 🧪 + browser |
| **Staff-canceled** | **admitted** | ⛔ **refused**, cannot be reactivated from the scanner | 🧪 + browser |
| Canceled between lookup and Check In | admitted | ⛔ refused (re-read under lock) | 🧪 |
| Ticket of an event the scanner does not manage | not found | ✅ not found / 403 | 🧪 + browser |
| Unknown / malformed / empty / > 1000 chars | 404 / 422 | ✅ same | 🧪 |
| Customer account on scanner routes | 403 | ✅ 403 | 🧪 |
| Past event | admitted (no date rule) | ✅ unchanged (no rule added) | — |
| New secure QR (`TKH-…`), only with `TICKET_SECURE_QR_PAYLOAD=true` | n/a | ✅ admitted | 🧪 + browser |
| Number of a secure ticket, with `TICKET_SCANNER_STRICT=true` | n/a | ⛔ refused | 🧪 |
| Scanner library | unpkg latest (2.3.9 since 2026-12-06) | ✅ same 2.3.9, from this site, SRI | 🧪 + browser |

## Dependencies between switches

```
deploy (S2 + S3 + S6 + S3b on; S1 switches off)
   └─► TICKET_SECURE_QR_PAYLOAD=true      only after the scanner devices have scanned a TKH- code on staging
          └─► TICKET_SCANNER_STRICT=true  safe any time after; only affects tickets that have a TKH- payload
```
The mobile staff scanner (PR #176) needs this hotfix's `TicketCheckIn` to be deployed first.
