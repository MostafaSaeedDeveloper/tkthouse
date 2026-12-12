# Scanner "Check-out" = administrative Check-in reset

Check-out does **not** mean the customer left. Staff use it so the same QR can be checked in again (e.g. day 2 of a multi-day ticket); staff decide eligibility from the ticket type and Entry History. No day/gate/session logic exists.

* Audit action `check_in_reset` (earlier development name `check_out` is read identically; no record is rewritten). Rejections: `check_in_reset_rejected_not_checked_in|refunded`.
* Active state = `tickets.status` (`checked_in` / `not_checked_in`). `checked_in_at` is kept as the **last historical check-in**. A new check-in overwrites it with the new time.
* States: `ready` (Ready for Check-in), `inside` (Already Checked In), `canceled` (Entry Denied: canceled/refunded, no actions).
* History actions: `check_in`, `reset` ("Check-out (Reset)"), `status_update` ("Status Updated": old undo logs, reason unknown). Lookups/rejections/cancellations are not history. Nothing is invented for legacy tickets (`total_check_ins` is null when a legacy check-in has no log).
* Times: ISO-8601 in the application timezone (Africa/Cairo); the `attendance.timezone` field names it. Never the device zone.
* Atomic: row lock + re-read; duplicate/stale Check-in or Check-out returns 409 and adds no history.

## Contract for the Flutter staff app (same endpoints, `Accept: application/json`, `?lang=ar|en` or `Accept-Language`)
`POST dashboard/scanner/lookup {code}` · `POST dashboard/scanner/{ticket}/status {status:checked_in}` · `POST dashboard/scanner/{ticket}/check-out`
Each returns `ok, message, ticket_number, attendance{state, valid, can_check_in, can_check_out, timezone, last_check_in, last_check_in_by, last_check_out, total_check_ins, history[{action, at, staff, event}]}, html`. Show the confirmation ("Reset Previous Check-in?" / Cancel / Confirm Check-out) before calling check-out; do not auto check-in after it; refresh from the response.
The Flutter project is **not in this repository**, so the native UI could not be implemented or tested here.
