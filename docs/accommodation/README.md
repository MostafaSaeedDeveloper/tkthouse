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
   - **Totals strip**: lines and units found, admission lines excluded, units proven, units to import, units applied, unproven lines and stale lines. It must add up before you go on.
   - **2. Products**: lists **every** product of the source event, plus deleted products and other-event products that still appear on its orders (badges *deleted* / *other event*). The list is built from product ids, never from names. Classify each one as a stay (unit type + period) or as **admission**. The button **"Classify the N plain-name product(s) as admission"** handles the ordinary tickets in one step. A product added after preparation shows up through **Re-check source** and blocks activation until it is classified.
   - **3. Earlier sales**: one row per order line of the source event (mixed orders give one row per line). Each row shows its state (*stay*, *unclassified*, *orphan* = product no longer exists, *mismatch* = product of another event), the proof basis (paid / pending / closed / partial refund with the refunded quantity) and the proven quantity.
     - Lines with a proven quantity can be accepted with **Accept proposals**.
     - If the remaining quantity cannot be proven (for example a refund that names no quantity), the line stays blocked until a reviewer enters the **quantity and a reason**.
     - Entering a quantity other than the proven one, importing a line that is not a stay line, or skipping an open (paid/pending) line also needs a reason.
     - Closed lines (refunded / cancelled) can never be imported.
     - Orphan lines with the same text can be decided together (one form per text group), but the reviewer still chooses the type, period, decision and reason. **Nothing is ever allocated from text alone.**
     - Every decision records who, when, the quantity, the reason and a fingerprint (basis) of the order line. If the order, its payment or the product changes afterwards, the line becomes **stale** and has to be reviewed again.
   - **Apply reviewed bookings**: each line is applied in its own transaction that locks the listing, then the order line, order, decision and mapping. It re-reads them and refuses a line that changed since review. It reconciles by unit index (unit 1, 2, …), so running it twice changes nothing, and a unit that lapsed is re-acquired. Prices, tickets, payments, QR codes and messages are not touched.
   - **Activate** (`accommodation.cutover` + confirmation box): re-checks everything under the same locks as checkout. It blocks with a reason that says what to fix if there is an unclassified/new product, an undecided or stale line, a line that does not hold all its units, excess units, a conflict, or a product changed since review. Only then does it retire the mapped old products (inactive, not deleted) and open the listing.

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

### Pause, rollback and resume

- **Pause** (setup page or `--pause`, `accommodation.manage`) is always possible. New stay sales stop at once, the link disappears from After Hours, and existing reservations and staff access stay as they are.
- **Rollback** (review page, `accommodation.cutover`) always pauses. It gives the old products back **only** if nothing is protected: no confirmed, checked-in or conflict stay, no live hold, and no pending order still being paid for a stay. The old products have no stock limit, so reopening them next to committed stays could oversell. If anything is protected, the old products stay closed and the page explains why.
- **Resume** (setup page) re-checks under lock. If the old products are on sale again after a restore, resume is refused on the server, and the setup page shows *"reopen through a fresh activation"* instead of the Resume button. The listing can then only reopen through **Review & cutover → Activate**, which needs `accommodation.cutover`. Someone with only `accommodation.manage` cannot get around this. A normal pause (old products still retired) can be resumed by `accommodation.manage` after the locked check.
- A retired mapped product cannot be switched back to active in the event editor ("…can only be reopened from Accommodation → Review & cutover"), and checkout refuses it even from a stale cart. Other tickets of the event are not affected.

### Stock must match the confirmed count

The **confirmed stock** of a unit type is the most that is ever sold, even if more units exist. If a type has more active units than the confirmed stock, the listing cannot be published or resumed and checkout for that type says it is temporarily unavailable. Setup shows the exact fix, for example *"“Hut”: 10 active units but the confirmed stock is 6. Deactivate 4 unit(s) … or confirm 10 if that is the real count."* Occupied units are never deleted. If there are fewer units than the target, only the real units are sold (a warning, no extra stock is invented). The 10-per-order limit is never treated as stock.

### Late payments and conflicts

A payment that arrives after the hold expired is planned as **one booking under lock**. Every row keeps its own period, and no unit is used twice for overlapping rows. If the whole booking cannot be allocated, the payment is kept, every row of that booking goes to **Conflict** with no unit, no voucher is sent, no admission ticket is created, no refund is made, and staff are notified once. Staff resolve it from the reservation page (**Assign unit**, which respects the confirmed stock). When the last row is resolved, exactly one voucher goes out. A legacy line in the same order keeps its own handling.

### Voucher QR

The voucher QR image is generated on the server with `chillerlan/php-qrcode` (PNG with GD, SVG otherwise). No external image service is used, and the stay token never appears in an external URL. The booking reference is printed next to the QR as a fallback. The QR opens the read-only staff voucher page, which needs a logged-in user with accommodation permissions. Admission QR codes and the scanner are unchanged.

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

**Everything below is simulated.** All runs used isolated, disposable databases (SQLite in memory, and a throwaway local MariaDB). The After Hours fixture (`tests/Support/StayFixtures.php`) copies the **shape** of the real event with invented ids, buyers, orders, stock (10 units), times (14:00 / 12:00) and rates. None of these values are real, and no production database, gateway, mailer or provider was contacted.

```bash
php artisan test tests/Feature/Accommodation
```

Result: **69 tests, 68 passed + 1 risky** (375 assertions).

| Test file | Tests | Covers |
|---|---|---|
| `CorrectionsRegressionTest` | 17 | one reproduction per reported issue (1a–1j, 2a–2c, 3a–3b, 4a, 5a) |
| `LegacyAuditTest` | 10 | renamed product with and without its old id, deleted product, duplicate names, admission-only item, mixed order, partial refund, paid between review and apply, changed product, new sale after preparation, seeder + apply run twice, read-only dry run |
| `ChannelAndSettlementTest` | 14 | pause/resume, rollback with and without stays, direct resume after restore, stale carts, permissions, late payment, safe reactivation, duplicate callbacks, delayed worker, retry, failed transaction, staff recovery with exactly one voucher, legacy line not dispatched, stock before/after activation |
| `StayInventoryTest`, `StayCheckoutTest`, `AfterHoursCutoverTest`, `AccommodationAdminTest` | 28 | the original coverage (nights/full stay, all-or-nothing, checkout, cutover, admin permissions) |

**Regression evidence.** The 17 regression tests were written first and run against the unchanged code: **14 failed, 3 passed**. The 3 that passed show safeguards that already existed: a new sale after preparation blocks activation, a renamed mapped product keeps its mapping and blocks through drift, and an order paid between review and apply is confirmed. After the fixes, all 17 pass.

**Fixture reconciliation totals** (from `LegacyAuditTest`, synthetic data):

| | Before review | After review + apply (run twice) |
|---|---|---|
| Order lines / units found | 8 / 12 | 8 / 12 |
| Admission lines / units excluded | 0 / 0 | 2 / 5 |
| Units proven by payment/refund records | 0 | 4 |
| Units to import (proven + reviewer-entered) | 0 | 6 |
| Units applied | 0 | 6 (same after the second run) |
| Unproven lines (need quantity + reason) | 1 | 1, decided with a reason |

### Concurrency on MySQL/MariaDB

`tests/Feature/Mysql/StayConcurrencyMysqlTest.php` starts **independent PHP processes** (`tests/Support/stay_concurrency_worker.php`). The first process takes its lock, signals through a file and holds the lock for 1.5 s. The second process starts its operation during that window and has to wait. The test then asserts the outcome, that the second process really waited (over 1 s), and that it decided on fresh data after the wait.

| Race | Result (MariaDB 10.11, REPEATABLE READ) |
|---|---|
| Two checkouts for the last unit | one wins; the other waited, then got "fully booked" |
| 8 checkouts released together for 2 units | exactly 2 succeed, each unit allocated once |
| Late settlement first, then a new checkout | the settlement keeps the unit; the checkout is refused |
| New checkout first, then the late settlement | the settlement goes to Conflict (staff review), with no partial confirmation |
| Cutover first, then a legacy checkout of the old product | legacy checkout refused after the wait |
| Legacy checkout first, then the cutover | activation refused ("no reviewed decision"); listing stays draft |

7 of 7 passed in each of three repeated runs. Running the harness also found a real **deadlock** between a late settlement and a checkout, because they took their locks in different orders. Fixed: every accommodation write now locks the listing row first, then reservations, then units (`StayInventory::lockListings`), and decisions use locking reads.

The test skips itself unless `DB_CONNECTION=mysql`. The worker refuses to run unless the database name ends in `_test` or `_race`, the host is local, and the environment is not production. **Never point it at live data.**

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=tkt_stay_race DB_USERNAME=<user> DB_PASSWORD=<password> php artisan test tests/Feature/Mysql/StayConcurrencyMysqlTest.php
```

Prerequisite: an empty, disposable database. Each test runs `migrate:fresh` on it.

### Full suite

| | Failed | Passed | Risky | Skipped |
|---|---|---|---|---|
| Before any accommodation work | 62 | 767 | 13 | 19 |
| After the corrections | 62 | 835 | 14 | 26 (+7 = the MySQL tests on SQLite) |

The 62 failing tests are **identical by name** to the baseline and are not caused by this work. Checkout, payment, ticket issuance and scanner tests that passed before still pass. `git diff` shows no change to scanner, gate, attendance or payment gateway files.

**Risky warnings (not suppressed).** All of them come from one cause: `@section('og_image', …)` with a value that is null (an event without an image) makes Laravel open an output buffer that is never closed. The accommodation page is fixed (`(string)` cast). That removed 2 of the 3 new warnings. The third new one (`the book accommodation link shows only while booking is open`) and the 13 existing ones render the general event page `resources/views/front/events/show.blade.php`, which has the same line. It was left alone because it is outside accommodation. The one-line fix is the same cast.

Screenshots: `docs/accommodation/screenshots/` (desktop and 360 px mobile), from the first delivery.

---

## 4. Risks and limits

- Concurrency was verified on a local, disposable MariaDB only. Repeat the harness on the staging database engine and version before real sales.
- The old products have no stock field, so they can never be safely sold next to the listing. This is why a rollback reopens them only when nothing is committed.
- The console preparation step and seeder need no actor, because they only create draft records. Apply, activate and pause require `--actor`.
- Existing quirk, left unchanged: the order "complete" check expects a `Delivery sent: order_invoice_paid` log entry that is never written.
- New dependency: `chillerlan/php-qrcode` ^5.0 (and `chillerlan/php-settings-container`), used only for stay vouchers.
- Staff with **only** accommodation permissions can open the dashboard (needed for front-desk users).

---

## 5. قائمة قرارات المشغّل (After Hours)

القرارات التالية لا يتخذها النظام، ويجب أن يتخذها شخص مسؤول. لم يُدخَل أي رقم أو سعر أو موعد حقيقي في النظام.

1. تأكيد أن الحدث المصدر هو فعلًا `/events/after-hours`.
2. تصنيف كل منتج في الحدث المصدر: إقامة (النوع والفترة) أو تذكرة دخول، بما في ذلك المنتجات المحذوفة أو الجديدة.
3. تحديد العدد الحقيقي المؤكَّد لكل نوع (Hut وTent وLarge Tent)، وإيقاف أي وحدات زائدة. الحد الأقصى 10 لكل طلب هو حد شراء وليس مخزونًا.
4. تحديد مواعيد الوصول والمغادرة لكل فترة ثم تأكيدها.
5. تحديد سعر كل نوع في كل فترة.
6. لكل طلب قديم لا تثبت كميته (مثل استرداد جزئي غير محدد الكمية): إدخال الكمية الصحيحة مع سبب مكتوب.
7. لكل سطر يتيم (منتج محذوف) أو مختلف: اختيار النوع والفترة والقرار مع سبب.
8. مراجعة أي سطر «قديم/stale» من جديد بعد تغيّر الطلب أو الدفع.
9. حل حالات «Conflict» (دفع متأخر بدون وحدات كافية) بتعيين وحدة أو بالتواصل مع العميل، وفق سياسة الإدارة.
10. تحديد من يحصل على صلاحية `accommodation.cutover`، وموعد التفعيل.
11. عند التراجع: الموافقة على أن المنتجات القديمة تبقى مغلقة إذا كانت هناك إقامات مؤكدة، وأن إعادة الفتح تتم بتفعيل جديد فقط.
