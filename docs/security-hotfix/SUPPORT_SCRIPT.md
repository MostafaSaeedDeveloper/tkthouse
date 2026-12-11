# Support script: "my ticket link doesn't work"

**Never** send a ticket PDF or QR to an address or phone number that is not already on the booking. Never read out a
download link over the phone.

## 1. Customer opened an old link (`tkthouse.com/t/…`) and sees "Get your ticket"
> For your security, ticket links now expire. On that page, press **"E-mail me this ticket"**. We send a new link to
> the e-mail address used for the booking (and to the ticket holder's address, if different). The link works for 3
> days. Your ticket and its QR code have not changed.

## 2. Customer did not get the e-mail
1. Ask them to check spam/junk and wait 5 minutes.
2. Ask which e-mail they booked with. Use **`tkthouse.com/tickets/access`**: enter that address and they receive links
   for every recent ticket booked with it or held under it.
3. Limits: 3 mails per ticket per day, 3 per address per hour. After that, wait or move on to step 4.
4. If they no longer have access to that inbox: **do not change it on a call**. Ask them to sign in to their account
   (My tickets). If they have no account, escalate to an admin, who verifies identity (order number, phone on the
   booking, payment details) and then sends the ticket from the dashboard to the address on file, or corrects the
   address under the normal admin process.

## 3. "The link says it expired or was used too many times"
> Links expire for your safety. Please use "E-mail me this ticket" again, or sign in to your account to download it.

## 4. Customer is signed in
> Open **My tickets** → your ticket → **Download**. That always works for the account that booked.

## 5. "I forwarded the link / lost my phone"
Admin runs `php artisan tickets:revoke-links <ticket number>`. This only stops old links. It does **not** change the
QR code, so it does not stop a copy of the QR from being scanned. If a copied QR is suspected, the door team checks ID,
and an admin can cancel and re-issue the ticket under the normal process.

## 6. At the door: "Entry denied — CANCELED"
The ticket was canceled in the dashboard (not by a refund). Only an administrator can reactivate it (Tickets → edit →
status "Not checked in"), after checking why it was canceled.
