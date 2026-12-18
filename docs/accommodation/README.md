# Accommodation (stays): operator runbook

Accommodation is a new **event type**. An accommodation listing sells physical units (Hut, Tent, …) for fixed stay
periods (Night 1, Night 2, Full stay). It never sells admission tickets and never creates them. The existing scanner,
tickets, QR codes, checkout, gateways, fees, coupons, refunds, invoices, Wallet and reports work as before.

This feature does **not** include multi-day admission, sessions, gates, packages, re-entry or any scanner change.

---

## 1. What was added

| Area | Name |
|---|---|
| Migration | `database/migrations/2026_12_27_000001_create_accommodation_tables.php` (additive only; `down()` refuses to drop tables that hold data) |
| New tables | `stay_unit_types`, `stay_units`, `stay_periods`, `stay_rates`, `stay_reservations`, `stay_activity`, `stay_source_mappings`, `stay_legacy_decisions` |
| New columns | `events.event_type` (default `standard`), `events.source_event_id`, `events.setup_key`, `events.timezone`, `events.booking_terms`, `events.stay_sales_paused_at`; `order_items.item_type` |
| Permissions | `accommodation.view` (see bookings), `accommodation.operate` (front desk: arrival / departure / no-show), `accommodation.manage` (setup, rates, units, cancel, reconciliation), `accommodation.cutover` (activate / roll back the After Hours cutover). The migration grants view/manage/operate to roles that already have `events.update`. **Nobody gets `accommodation.cutover` automatically.** |
| Config | `config/accommodation.php` (hold grace, approval hold, default timezone, After Hours source slug / expected identity / setup key) |
| Command | `php artisan accommodation:after-hours` (dry run, preparation, report, apply, activate, pause) |
| Seeder | `Database\Seeders\AfterHoursAccommodationSeeder`, run explicitly. It is **not** part of `DatabaseSeeder` |
| Scheduler | `accommodation:expire-holds` every minute (housekeeping only; a lapsed hold already stops blocking without it) |
| Admin | Sidebar → **Accommodation**: listings, setup, bookings, reservation detail, After Hours review |
| Customer | `/events/{listing-slug}` stay booking page; one-page checkout; confirmation; account order page; stay voucher PDF |

### How a booking works

1. The customer picks a period, then a quantity per unit type. The price is per unit for the whole period, never per guest or per night.
2. Placing the order holds real units under a row lock (all or nothing). Two stays overlap when `existing_start < new_end AND existing_end > new_start`, so Night 1 and Night 2 never block each other but Full stay blocks both.
3. Payment confirms the held units exactly once. Duplicate or late callbacks are safe. If a late payment finds no free unit, the reservation becomes **Needs review** (conflict): the money is recorded, no voucher is sent, and staff are notified. The system never overbooks.
4. The customer gets one stay voucher e-mail/PDF. The voucher QR encodes `stay_…`, a separately namespaced booking token that the admission scanner can never resolve. Opening the token as staff is read-only and only shows the reservation page.
5. Arrival / departure / no-show / cancel happen **only** on the admin reservation page as POST actions with confirmation. They never touch any ticket, `checked_in_at` of a ticket, QR or scan log.

---

## 2. After Hours setup: steps in order

All commands are safe to repeat. Run them against the intended database only after a backup. **I did not run any of them on production.**

```bash
# 0. Migration (additive)
php artisan migrate
```

```bash
# 1. Read-only preview: shows the source event, its accommodation products, prices, max per order, sales by status, and what WOULD be created. Writes nothing.
php artisan accommodation:after-hours --dry-run --source=after-hours
```

If the slug is missing, matches more than one event, or the identity check fails (name / dates), the command stops and writes nothing. After you have verified the event yourself, pass its id:

```bash
php artisan accommodation:after-hours --dry-run --source=after-hours --source-id=<verified id>
```

```bash
# 2. Create the DRAFT listing, draft periods (Night 1, Night 2, Full stay: dates only, no times, unconfirmed),
#    unit types Hut / Tent / Large Tent (no stock, no bookable rates) and PROPOSED product mappings. Idempotent.
php artisan db:seed --class=AfterHoursAccommodationSeeder
# (equivalent: php artisan accommodation:after-hours --source=after-hours)
```

3. **Admin → Accommodation → Forgotten Island → Setup** (needs `accommodation.manage`):
   - Enter check-in / check-out times for each period, tick **Confirmed** and open the periods you want to sell.
   - Confirm each unit type's real stock count, then **Generate units** (or paste unit codes).
   - Enter the rate for each type × period. The old product price is shown only as a reference, and a suggested rate is not bookable until confirmed.
4. **Admin → Accommodation → Forgotten Island → Review earlier sales** (`/dashboard/accommodation/listings/{slug}/review`):
   - **1. Products**: confirm which unit type and which stay each old product granted (or reject it).
   - **2. Earlier sales**: one row per order line. Accept the proposals, and decide each line marked *Review* yourself (partial refunds, renamed/unlinked lines). Closed (refunded/cancelled) orders are never imported.
   - **3. Apply reviewed bookings**: attaches units to the original order lines. Paid lines become confirmed stays and pending lines hold their unit. No order, payment, ticket, QR, PDF or message changes, and nothing is sent to customers.
   - **4. Activate**: only someone with `accommodation.cutover` can do this, after ticking the confirmation box. It re-checks everything under lock, marks only the **mapped** old accommodation products inactive (kept, not deleted), and opens the listing. The "Book accommodation" link then appears on `/events/after-hours`.

The same write steps are available from the console, always with a named, authorised actor:

```bash
php artisan accommodation:after-hours --report
```

```bash
php artisan accommodation:after-hours --apply-legacy --actor=<staff e-mail with accommodation.manage>
```

```bash
php artisan accommodation:after-hours --activate --actor=<staff e-mail with accommodation.cutover>
```

```bash
php artisan accommodation:after-hours --pause --actor=<staff e-mail with accommodation.manage>
```

### Pause and rollback

- **Pause** (setup page or `--pause`): new stay sales stop at once, the link disappears from After Hours, and existing reservations stay valid.
- **Rollback** (review page, `accommodation.cutover`): pauses the listing and can give the old products back (restores the status each one had before). It refuses while a new-channel checkout still holds units. Nothing is deleted.

### What is prefilled vs what a human must confirm

| Value | Prefilled from the database | Must be confirmed by the organiser |
|---|---|---|
| Source event | slug `after-hours`, name, venue, dates are **checked**, not assumed | yes: verify it is the right event |
| Listing name / venue / dates | copied from the source (Forgotten Island, 31 Dec 2026 – 2 Jan 2027) | review |
| Periods | Night 1, Night 2, Full stay: dates only | **check-in / check-out times** and confirmation |
| Unit types | Hut (2–3), Tent (2), Large Tent (3–4), parsed from product names | names / capacity review |
| Stock per type | **none** (max 10 per order is a purchase limit, not inventory) | **real count of each type** |
| Rates | none bookable; old list prices 2,000 / 1,500 / 2,500 EGP shown as reference | **price per type per period** |
| Which stay each old product granted | unknown | **Night 1, Night 2 or Full stay per product** |
| Earlier orders | listed with status, quantity, ticket numbers | **import / skip per line** for anything marked Review |
| Activation timing, cutover permission | — | **who and when** |

The values 2 PM / noon, 3,500 / 2,500 / 4,000 EGP and 10 units are **not** in the data and were not entered anywhere.

---

## 3. Verification done

All runs used an isolated local SQLite database (tests: in-memory; demo: a scratch file). **Everything below is fixture data, not production data**: the After Hours fixture (`tests/Support/StayFixtures.php`) copies the shape of the real event (3 accommodation products + 6 ordinary tickets) with invented ids, buyers, orders, stock (10 units) and times (14:00 / 12:00).

```bash
php artisan test tests/Feature/Accommodation
```

The command above gives **25 passed** (195 assertions). The three "risky" notices are the existing front layout's output buffer warning, which 13 existing event-page tests also get.

| Test file | Covers |
|---|---|
| `StayInventoryTest` | night overlap, full stay vs nights, adjacency, all-or-nothing, hold expiry exactly once, release only own holds, idempotent confirmation, late payment → conflict (no overbooking), forged / cross-event / disabled rate / limit / paused selection |
| `StayCheckoutTest` | listing page, full checkout with fake gateway → confirmed stays, no admission tickets, one voucher e-mail, duplicate callback, fully booked + forged URLs, price change refused, failed order releases units, public lists exclude listings |
| `AfterHoursCutoverTest` | dry run changes **zero rows in every table** (command and service), missing/wrong source refused without writes, draft creation, idempotent rerun keeps edits, reviewed apply (paid/pending/partial/mixed/unlinked; refunded skipped), activation retires only the 3 mapped products, old tickets/QR unchanged, no mail sent, retired product cannot be bought, rollback restores and keeps data, applied decisions locked, Book accommodation link only while open, command needs an authorised actor |
| `AccommodationAdminTest` | permissions (view/operate/manage), managed-events scoping, arrival/departure once and never touching tickets, read-only voucher route, event type locked once data exists, new listing saved as draft and sent to setup |

**Full suite**: before the change, 62 failed, 767 passed. After the change, 62 failed, 792 passed. The 62 failing tests are **identical** to the baseline (diffed by name). They were already failing and are not caused by this work.

`git diff` shows no change to any scanner file or scanner route.

Screenshots: `docs/accommodation/screenshots/` (desktop and 360 px mobile):
event type selection (01), periods & rates (02), After Hours import review (03), booking page (04), fully booked (05),
checkout summary (06), confirmation with reservation details (07), admin bookings and reservation detail (08),
sample voucher (09), and the "Book accommodation" link on After Hours (00).

---

## 4. Risks and limits

- **MySQL locking was not exercised locally** (no MySQL server here). The design locks unit rows in ascending id order inside transactions (`SELECT … FOR UPDATE`). SQLite serialises writes, so concurrency was reasoned about and unit-tested, but not load-tested. Run a staging check on MySQL before activation.
- **Voucher QR image** uses the same external `api.qrserver.com` image approach as the rest of the site. The QR content is only the `stay_…` token, which contains no personal data.
- The console preparation step and seeder need no actor, because they only create draft records. Apply, activate and pause require `--actor`.
- Existing quirk, left unchanged: the order "complete" check expects a `Delivery sent: order_invoice_paid` log entry that is never written.
- 62 existing test failures are unrelated to this work.
- Staff with **only** accommodation permissions can now open the dashboard (needed for front-desk users). The dashboard access middleware's permission list was extended by those four names; nothing else changed there.

---

## 5. قائمة قرارات المشغّل (After Hours)

القرارات التالية لا يتخذها النظام، ويجب أن يتخذها شخص مسؤول:

1. تأكيد أن الحدث المصدر هو فعلًا `/events/after-hours` (After Hours، Forgotten Island، 31 ديسمبر 2026 – 2 يناير 2027).
2. تحديد العدد الحقيقي لكل نوع: Hut وTent وLarge Tent. (الحد الأقصى 10 لكل طلب هو حد شراء وليس مخزونًا.)
3. تحديد مواعيد الوصول والمغادرة لكل فترة (Night 1، Night 2، Full stay) ثم تأكيدها.
4. تحديد سعر كل نوع في كل فترة.
5. تحديد الإقامة التي كان يمنحها كل منتج قديم: Night 1 أو Night 2 أو Full stay.
6. اتخاذ قرار استيراد أو تخطّي لكل طلب قديم عليه علامة «Review» (الاسترداد الجزئي والسطور غير المرتبطة).
7. تحديد من يحصل على صلاحية `accommodation.cutover`، وموعد التفعيل.
