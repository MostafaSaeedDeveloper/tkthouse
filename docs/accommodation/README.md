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

Prerequisites on the server (once per deploy):

```bash
# Locked PHP dependencies, including chillerlan/php-qrcode (local QR rendering for stay vouchers). Uses composer.lock as committed.
composer install --no-dev --optimize-autoloader
```

The voucher QR is rendered as PNG when the PHP GD extension is present, otherwise as SVG. No external QR service is called in either case.

```bash
# 0. Migrations (both additive; they only create accommodation tables/columns):
#    2026_12_27_000001_create_accommodation_tables      (stays, units, periods, rates, reservations, mappings, decisions, activity)
#    2026_12_28_000001_accommodation_review_audit       (decision unit type, quantity, reason, basis, version)
php artisan migrate --pretend   # read the SQL first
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
4. **Admin → Accommodation → Forgotten Island → Review earlier sales** (`/dashboard/accommodation/listings/{slug}/review`, needs `accommodation.manage`). The sequence below writes **only** accommodation review records (mappings, decisions, activity) until step 4.6. Orders, payments, tickets, QR codes and messages are never changed.
   1. **Re-check source** (button at the top). Re-reads the source event and adds any new product as "to classify". It never overwrites your edits.
   2. **Products.** Lists every product **owned by** After Hours, plus deleted products that still have sales. Classify each one as accommodation (unit type + the stay it granted) or **admission**. **"Classify the N plain-name product(s) as admission"** handles the ordinary tickets in one audited step.
      - A product owned by **another event** is never listed here and is never mapped, retired or restored from this screen, even if an old After Hours line references it. If an earlier version left such a mapping, a red box blocks every cutover step until someone with `accommodation.cutover` clicks **Release other-event mappings**. That removes the mapping (audited), and a product it had switched off gets back its previous status.
      - If a product changed after review (rename, price, status, deletion), it shows **Changed since review**. Saving the row, or any other row, does not accept the change. Tick **I reviewed the current product** on that row and save.
      - **Correct a classification** (inside the admission list): change a product wrongly classified as admission, with a reason. Changing an earlier classification always needs a reason. A product whose lines already hold stays cannot be taken out of accommodation: cancel or reassign those stays first.
   3. **Earlier sales.** One row per order line of After Hours (each line and quantity once). Lines that reference another event's product are shown as *Other event — check*, with the owner named, for an explicit decision. They are not excluded as admission, and the other event's own sales are not counted.
      - **Accept proposals** saves the proposed decision for proven lines.
      - An unproven quantity (for example a refund that names no quantity) needs a quantity and a reason. So do a quantity other than the proven one, an import of a line that is not a stay line, a skip of a paid or pending line, and a stay different from what the product grants (a per-order exception).
      - **Text groups** (undecided lines without a product link, same text): the form lists the exact items it will decide. Already decided lines are never part of a group. If a line was added or decided after the page loaded, nothing is saved and you are asked to reload.
      - A decision records the payment state and the terms it relied on (unit type and stay). It becomes **out of date**, and must be reviewed again, when:
        - a skipped unpaid line gets paid;
        - the line is refunded or cancelled;
        - the product's reviewed type or stay is corrected (documented per-order exceptions keep their stay).
        A pending import that is paid with unchanged terms does **not** need a new review: it is confirmed once, without a message.
      - A line that already holds stays can be re-decided, with a reason (for example after a refund of one identified unit). Its existing stays are never changed automatically. Extra units, or units with other terms than reviewed, are shown on the line and block activation until staff cancel them from the reservation page.
   4. **Apply reviewed bookings.** Per line, under lock: re-reads the order, line, decision, mapping and product ownership. It refuses a line that changed since review, and never applies superseded terms. Reconciled by unit index, so running it twice changes nothing.
   5. Check the **totals strip**: units = admission + imported + closed/refunded + declined + undecided.
   6. **Activate** (`accommodation.cutover` + confirmation box): re-checks everything, including product ownership, under the same locks as checkout. Only then does it retire the confirmed After Hours products (inactive, not deleted) and open the listing.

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
- Rollback and activation only ever change products **owned by** After Hours. A mapping that points at another event's product blocks both until it is released.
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

**Everything below is simulated.** All runs used isolated, disposable databases (SQLite in memory, and a throwaway local MariaDB 10.11 with a restricted account). The After Hours fixture (`tests/Support/StayFixtures.php`) copies the **shape** of the real event with invented ids, buyers, orders, stock (10 units), times (14:00 / 12:00) and rates. None of these values are real. No production or staging database, gateway, mailer or provider was contacted.

### Safe test prerequisites

- The normal suite runs on SQLite in memory (`phpunit.xml`): `php artisan test`. It never needs a server.
- Run `php artisan config:clear` first if a config cache exists: a cached config ignores the test environment.
- The MySQL/MariaDB race tests are **destructive** (each test runs `migrate:fresh`). They only run when **all** of these hold:
  - you opt in with `STAY_RACE_TESTS=1`;
  - `APP_ENV=testing`, no cached config, no `DB_URL`/`DATABASE_URL`, and the cache store is `array`;
  - the host is loopback over TCP, with no unix socket unless it is exactly `STAY_RACE_SOCKET`;
  - the database name ends in `_race` or `_test`;
  - a dedicated account (not root/admin, name containing `race` or `test`) whose grants reach **only** that database (`USAGE` on `*.*`).
  `tests/Support/DisposableRaceDatabase.php` checks this after the app boots and before any reset, first on the configuration, then on the live connection (`DATABASE()`, `CURRENT_USER()`, transport, `SHOW GRANTS`). Each worker process runs the same check. On any mismatch nothing is reset.

```bash
# One-time, on a throwaway local server (example names):
#   CREATE DATABASE tkt_stay_race;
#   CREATE USER 'race'@'127.0.0.1' IDENTIFIED BY '<password>';
#   GRANT ALL PRIVILEGES ON tkt_stay_race.* TO 'race'@'127.0.0.1';
STAY_RACE_TESTS=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=tkt_stay_race DB_USERNAME=race DB_PASSWORD=<password> php artisan test tests/Feature/Mysql/StayDatabaseDiagnosticsMysqlTest.php tests/Feature/Mysql/StayConcurrencyMysqlTest.php
```

**Disposable race testing is not staging testing.** Never point the race tests at a staging copy or any populated database: they wipe it. To check a populated staging copy, use only the non-destructive steps: `accommodation:after-hours --dry-run`, `--report`, and the review screen (sections 2–3) with no Apply or Activate, unless staging is meant to receive those writes.

### Results

```bash
php artisan test tests/Feature/Accommodation
```

Result: **105 passed + 1 risky** (626 assertions).

| Test file | Tests | Covers |
|---|---|---|
| `LegacyAuditTest` | 12 | full audit of historical sales, plus another event's product through prepare, bulk and manual classification, review, apply, activation and rollback; pre-existing foreign mappings; ownership changed after review |
| `ReviewScreenHttpTest` | 5 | authenticated HTTP posts: classify as admission, exact text groups (two identical labels, a new sale after the page loaded, forged ids), correcting a misclassified product, explicit acknowledgement of a renamed product, refusal for unauthorised users |
| `BuyerAgreementTest` | 6 | skipped-unpaid line later paid, pending import paid with the same terms, corrected product mapping before apply, reservation terms checked (not only counted), one identified unit refunded after apply and reconciled from the dashboard, the 12-unit reconciliation repeated |
| `RaceDatabaseGuardTest` | 6 (+20 data cases) | race-database guard refusals with a stubbed reset/probe and synthetic configuration, the booted-config check, the real race test refusing in a subprocess |
| `CorrectionsRegressionTest`, `ChannelAndSettlementTest` | 31 | the previous corrections round |
| `StayInventoryTest`, `StayCheckoutTest`, `AfterHoursCutoverTest`, `AccommodationAdminTest` | 28 | the original coverage |

**Regression evidence (this round).** The new tests in the first three files above were written first and run against the unchanged code: **13 failed, 10 passed** (the 10 were existing behaviour, including "a pending import that becomes paid with unchanged terms confirms once"). A direct probe of the unchanged code showed:
- a text group overwrote an earlier import with skip;
- the review screen rejected both the "admission" and the "text group" forms ("The selected action is invalid");
- preparation mapped another event's Hut with a suggested unit type, and bulk confirmation confirmed it.

After the fixes all of them pass.

**Fixture reconciliation** (synthetic): 12 units = **5 admission + 6 imported stays + 1 refunded (closed)** + 0 declined + 0 undecided. A second preparation + apply gives identical totals and identical reservation rows.

### Concurrency on MySQL/MariaDB

`tests/Feature/Mysql/StayConcurrencyMysqlTest.php` starts independent PHP processes (`tests/Support/stay_concurrency_worker.php`). The first one takes its lock and holds it for 1.5 s. The second starts during that window, must wait, and then decides on fresh data.

Diagnostic (separate test, `StayDatabaseDiagnosticsMysqlTest`): **MariaDB 10.11.14, REPEATABLE-READ**. It was read through `@@tx_isolation`, because this version has no `@@transaction_isolation`. An engine with neither variable is reported as unknown rather than failing.

| Race (6 cases) | Result |
|---|---|
| Two checkouts for the last unit | one wins; the other waited, then got "fully booked" |
| 8 checkouts released together for 2 units | exactly 2 succeed, each unit allocated once |
| Late settlement first, then a new checkout | the settlement keeps the unit; the checkout is refused |
| New checkout first, then the late settlement | the settlement goes to Conflict (staff review), with no partial confirmation |
| Cutover first, then a legacy checkout of the old product | legacy checkout refused after the wait |
| Legacy checkout first, then the cutover | activation refused ("no reviewed decision"); listing stays draft |

6 of 6 passed in each of three repeated runs, through the new guard. **Not run:** MySQL 8 or any other engine/version (the target engine is not known here).

### Full suite

| | Failed | Passed | Risky | Skipped |
|---|---|---|---|---|
| Before any accommodation work | 62 | 767 | 13 | 19 |
| After this round | 62 | 872 | 14 | 26 (+7 = the opt-in MySQL tests) |

The 62 failures are **identical by name** to the baseline. This round changed no scanner, gate, attendance, payment, ticket issuance or admission file. The first delivery touched `PaymentService` and `TicketIssuanceService` only to route stay lines away from admission issuance; their tests pass.

**Risky warnings (not suppressed).** 14 in total: the 13 pre-existing ones plus `the book accommodation link shows only while booking is open`. All come from `@section('og_image', …)` with a null value on the general event page `resources/views/front/events/show.blade.php`, which opens an output buffer it never closes. That page is outside accommodation and was left alone; the fix is a one-line `(string)` cast, as already done on the accommodation page.

Screenshots: `docs/accommodation/screenshots/` (desktop and 360 px mobile), from the first delivery. They do not show this round's new review controls.

---

## 4. Remaining blockers, risks and checks not run

Before real sales open:
- Real decisions are still missing: product classification, true unit counts, stay times, rates, a decision for every flagged order line (with quantity and reason where needed), and who holds `accommodation.cutover`.
- Repeat the race tests on a disposable database with the **same engine and version as staging/production**. Only MariaDB 10.11 was verified.
- On a staging copy: run the dry run and the review screen (non-destructive), then a full rehearsal of apply → activate → pause → rollback, if staging is allowed to receive those writes. **Not run** (no staging access here).

Risks and known limits:
- The old products have no stock field, so they can never be sold safely next to the listing. That is why a rollback reopens them only when nothing is committed.
- Existing decisions saved by an earlier version of this code would show as out of date and need one new review. None exist outside test databases.
- A separate, pre-existing payments test (`tests/Feature/Mysql/ConcurrencyMysqlTest.php`) still wipes any MySQL database it is pointed at with only `DB_CONNECTION=mysql`. It was not changed (outside accommodation) and is flagged for a separate fix. Do not run it with `DB_CONNECTION=mysql` against anything but a throwaway database.
- Existing quirk, left unchanged: the order "complete" check expects a `Delivery sent: order_invoice_paid` log entry that is never written.
- Staff with **only** accommodation permissions can open the dashboard (needed for front-desk users).

---

## 5. قائمة قرارات المشغّل (After Hours)

القرارات التالية لا يتخذها النظام، ويجب أن يتخذها شخص مسؤول. لم يُدخَل أي رقم أو سعر أو موعد حقيقي في النظام.

1. تأكيد أن الحدث المصدر هو فعلًا `/events/after-hours`.
2. تصنيف كل منتج يملكه After Hours: إقامة (النوع والفترة) أو تذكرة دخول، بما في ذلك المنتجات المحذوفة أو الجديدة.
3. منتجات حدث آخر لا تُصنَّف أبدًا هنا: إن ظهر تنبيه «mapping لمنتج حدث آخر» فيضغط صاحب صلاحية `accommodation.cutover` على «Release other-event mappings».
4. لكل سطر قديم يشير إلى منتج حدث آخر: قرار صريح مع السبب والمستند.
5. عند تغيّر منتج بعد المراجعة (اسم أو سعر أو حالة): مراجعته ثم وضع علامة «I reviewed the current product».
6. تصحيح أي منتج صُنِّف خطأً كتذكرة دخول من «Correct a classification» مع ذكر السبب.
7. تحديد العدد الحقيقي المؤكَّد لكل نوع ومواعيد الوصول والمغادرة وسعر كل نوع في كل فترة. الحد الأقصى 10 لكل طلب هو حد شراء وليس مخزونًا.
8. لكل سطر لا تثبت كميته أو يختلف عن المنتج (استثناء لطلب بعينه): إدخال الكمية أو الفترة مع سبب مكتوب.
9. مراجعة كل سطر «out of date» من جديد، مثل سطر تم تخطّيه لأنه غير مدفوع ثم دُفع، أو منتج صُحِّح نوعه أو فترته.
10. عند استرداد وحدة بعينها بعد التطبيق: تعديل القرار مع السبب، ثم إلغاء الإقامة الزائدة من صفحة الحجز.
11. حل حالات «Conflict» وفق سياسة الإدارة، وتحديد من يحصل على صلاحية `accommodation.cutover` وموعد التفعيل.
12. لا تُشغَّل اختبارات السباق إلا على قاعدة بيانات مؤقتة منفصلة، ولا تُشغَّل أبدًا على نسخة staging أو بيانات حقيقية.
