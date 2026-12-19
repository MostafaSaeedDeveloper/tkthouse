# Accommodation event type: technical report

Branch: `mosta/admiring-dirac-36famf`. Screenshots: `docs/screenshots/accommodation/` (each screen at 1440, 1024, 768, 390 and 360 px).

## 1. What changed

Accommodation is part of the existing event, ticket, checkout, order and ticket flows. There is no separate module, sidebar entry, checkout or payment path.

| Area | Change |
|---|---|
| Event editor | A new **Event type** block with two cards: Standard Event and Accommodation. An **Accommodation settings** block for stay periods, a readiness panel and the selector switch. On each existing ticket row: a **Ticket category** control (Admission / Accommodation), min/max guests, units, and a price-per-stay matrix. |
| Public event page (same URL) | A segmented control, **Event Tickets / Accommodation**, appears only when both kinds are on sale. An accommodation-only event shows the stay panel directly. Step 1 shows the stay cards; step 2 shows the accommodation cards with steppers. Both feed the existing summary, mobile sticky bar and CTA. |
| Checkout | Same checkout. The cart rows carry an optional `period_id`. The server re-validates the stay, the rate, availability, limits and the price. Accommodation units ask for one booking holder each (name, email, phone); there are no gender or social fields and no extra guest forms. |
| Payment settlement | A paid order whose stay can no longer be fulfilled is recorded as paid and flagged for review (`accommodation_unavailable`) through the existing review mechanism. No tickets are issued, and nothing is refunded automatically. |
| Orders | A type badge (Admission / Accommodation / Mixed) on orders of accommodation events, an **Order type** filter, stay details in the order view, and **Order Type** and **Accommodation** export columns. |
| Customer documents | Ticket page, My tickets, order page, confirmation page, ticket emails, the ticket PDF bundle and the invoice show a stay line. It appears only for items sold with a stay, so documents issued earlier render exactly as before. |
| Event insights | On accommodation events, **Admission Tickets Sold** and **Accommodation Units Sold** are shown separately. Revenue is unchanged: each order's total is counted once. Guest capacity is never counted as attendance. |

Not touched: the scanner (UI, routes, API, permissions), QR rules, check-in, attendance history, ticket statuses, ticket numbers, QR codes, payment gateways (Fawaterak v3, Paymob). There are no multi-day admission, re-entry, slide-to-check-in or arrival/departure features.

## 2. Event type and ticket reuse

- `events.event_type`: `standard` (default) or `accommodation`. `events.accommodation_selector_enabled` (default off) is the single switch between the two sales paths:
  - **Off**: accommodation tickets sell like any ticket, with no stay. This is how existing sales were made.
  - **On**: accommodation tickets sell only per stay, through the selector, and only tickets that pass the readiness checks are offered. The regular list never shows them, so there are never two sales paths for the same inventory.
- `event_tickets.ticket_category`: `admission` (default) or `accommodation`, plus `minimum_guests`, `maximum_guests`, `accommodation_inventory` (units) and `legacy_commitments`. **Accommodation tickets are the existing ticket rows**: same ids, names, colours, status, sort order and `max_per_order`. `max_per_order` stays a purchase limit and is never used as inventory.
- Converting standard → accommodation is allowed with orders; nothing historical changes (tested). Switching back to standard is refused while live stay bookings exist. Otherwise the stays and rates stay stored and hidden, and are never deleted.

## 3. Migration (additive)

`database/migrations/2026_12_27_000001_add_accommodation_event_type.php`

- New columns on `events`, `event_tickets` and `order_items` (stamp + stay snapshot: `ticket_category`, `accommodation_period_id`, `accommodation_check_in_at`, `accommodation_check_out_at`, `accommodation_snapshot` JSON). There is no foreign key from order items, so deleting a stay can never cascade into history.
- New tables `event_accommodation_periods` and `event_ticket_accommodation_rates` (unique ticket+period).
- Every step is guarded with `hasTable`/`hasColumn`; `down()` drops only what it added.

## 4. Historical data protection

- Every new order item stores an immutable snapshot: accommodation name, stay name, check-in/out, nights, guests, quantity 1, price, currency, timezone, event. Renaming or re-timing a stay later does not change sold items (tested).
- Old items are never re-stamped. An old item's category is derived at read time from its ticket.
- A stay that has bookings cannot be deleted from the editor; it is deactivated instead (tested).
- The seeder never touches orders, items, issued tickets, prices, limits, status or names (tested).

## 5. Availability

- Each accommodation ticket has one pool of units shared by all its stays. Intervals are half-open: a stay ending 12:00 and one starting 14:00 the same day do not overlap.
- A request is available when, at every moment of the requested stay, booked + requested ≤ units. The service checks the maximum overlap and needs no allocation records, because overlapping intervals can always be packed into that many units.
- Statuses that hold units: paid, partially refunded, pending approval, on hold, and pending payment within its deadline. Expired, canceled, rejected, refunded and soft-deleted orders release their units, and so do items whose ticket was canceled by a refund.
- Concurrency: availability is checked inside the order transaction after `lockForUpdate` on the event and ticket rows. The full quantity is reserved or nothing is (no partial fill). Verified with real parallel processes on MariaDB (`AccommodationConcurrencyMysqlTest`).
- Sales made before stays existed (no stay recorded): by default they occupy the whole event span, which is the conservative choice. The admin can mark them as excluded per ticket. Readiness blocks enabling until this is decided.

## 6. Commands

```bash
composer install
php artisan migrate
```

After Hours (event #38):

```bash
php artisan accommodation:after-hours --dry-run
```

This is read-only. It reports the verified event, the 9 products with their proposed classification, sales by status, commitments, ambiguous records, proposed changes, missing configuration and blocking issues. It exits non-zero on blocking issues.

```bash
php artisan db:seed --class=AfterHoursAccommodationSeeder
```

This is explicit, transactional and idempotent, and is not part of `DatabaseSeeder`. On its first run it sets the event type, marks 2728/2729/2730 as accommodation (6 admission tickets unchanged), fills guest capacities 2–3 / 2–2 / 3–4, and creates **draft** stays Night 1 (31 Dec → 1 Jan), Night 2 (1 Jan → 2 Jan) and Full Stay (31 Dec → 2 Jan) with **no times**, plus disabled rates with **no prices**. Later runs only fill empty guest fields; admin edits are kept. It never enables the selector.

Local preview only (refused outside local/testing, and refused if event #38 exists):

```bash
php artisan migrate:fresh --seed
```

```bash
php artisan accommodation:demo --force-local
```

The demo builds a synthetic event #38 with invented times, prices, inventory and orders, then opens `/events/after-hours`. Mail is faked.

## 7. Values needing confirmation before After Hours goes live

The admin enters these in the event editor; none of them were invented:

1. Check-in and check-out **times** for Night 1, Night 2 and Full Stay. The stays stay drafts (not sellable) until both times are set.
2. **Units** available for each of Hut (2–3), Tent (2) and Tent (3–4).
3. **Price per stay** for each type and stay.
4. For existing 2728–2730 sales made without a stay: keep them counting against every stay (default), or exclude them.
5. Guest capacities 2–3 / 2–2 / 3–4 were taken from the ticket names. Confirm them.

Then switch **Accommodation selector on the event page** on. The switch is refused until the readiness checks pass.

## 8. Tests

New: `AccommodationInventoryTest` (9), `AccommodationCheckoutTest` (16), `AccommodationEditorTest` (8), `AccommodationStorefrontOrdersTest` (7), `AfterHoursAccommodationSeederTest` (6), `Mysql/AccommodationConcurrencyMysqlTest` (2, runs with `DB_CONNECTION=mysql`).

Regression: the baseline before any change was 767 passed, 62 failed, 13 risky, 19 skipped. All 62 failures were already there, caused by older validation changes in checkout tests. After the change, the same 62 tests fail, matched by name, and there are no new failures. The 3 extra "risky" results are new event-page tests; they share an output-buffer warning that every existing event-page test already has. No existing test was modified.

Known limits and risks:
- The badge, filter and export use the stamped category, or for older items the ticket's current category. If an admin re-classifies a ticket, older unstamped items follow it.
- A late payment flagged `accommodation_unavailable` needs a staff decision (move the guest, or refund through the existing refund flow).
- Stay times use the app timezone, Africa/Cairo.

## 9. Deploy and rollback

Deploy: pull, `composer install --no-dev`, `php artisan migrate --force`, clear caches. No npm build. Assets are plain CSS/JS with filemtime cache-busting. Run the After Hours dry run, then the seeder, then complete the values in §7 in the editor.

Rollback: revert the code and **keep the schema**. The columns and tables are additive and ignored by older code, and keeping them preserves the stay snapshots of orders already sold. Only on a database with no stay sales, `php artisan migrate:rollback --step=1` removes everything this change added.

---

# دليل مختصر للإدارة: الإقامة

**تحويل الحفلة إلى حفلة إقامة**
1. افتح الحفلة من *Events* ← تعديل.
2. في **Event type** اختر **Accommodation**. الطلبات والتذاكر القديمة لا تتغير.

**فترات الإقامة**
- في **Accommodation settings** أضف الفترات، مثل Night 1 وNight 2 وFull Stay، وحدد لكل فترة تاريخ ووقت الدخول والخروج. عدد الليالي يُحسب تلقائيًا.
- الفترة التي ينقصها الوقت تبقى «مسودة» ولا تُعرض للبيع.
- يمكن إيقاف فترة أو نسخها أو تغيير ترتيبها، و«Apply to all» تطبق نفس الأوقات على كل الفترات.
- الفترة التي عليها حجوزات لا تُحذف، بل تُوقف فقط.

**تذاكر الإقامة**
- في التذكرة نفسها اختر **Ticket category = Accommodation**.
- أدخل أقل وأقصى عدد ضيوف، و**عدد الوحدات المتاحة** (وهو مشترك بين كل الفترات).
- أدخل **سعر الإقامة الكاملة** لكل فترة تريد بيعها. السعر للفترة كلها وليس لليلة.
- «Max per order» حد شراء فقط، وليس عدد الوحدات المتاحة.

**التفعيل**
- عندما تكتمل البيانات تظهر علامة **Ready**. فعّل بعدها **Accommodation selector on the event page**.
- قبل الاكتمال يرفض النظام التفعيل ويعرض ما ينقص.

**الطلبات**
- في *Orders* يظهر نوع الطلب (Admission / Accommodation / Mixed)، ويمكن التصفية بـ **Order type**.
- صفحة الطلب تعرض الفترة ومواعيد الدخول والخروج وصاحب الحجز لكل وحدة.
- إذا وصل دفع متأخر ولم تعد الإقامة متاحة، يُسجَّل الدفع ويُعلَّم الطلب للمراجعة (Accommodation unavailable). لا يوجد استرداد تلقائي، والقرار للفريق.

**After Hours**
- المعاينة بدون أي تعديل: `php artisan accommodation:after-hours --dry-run`
- التجهيز: `php artisan db:seed --class=AfterHoursAccommodationSeeder`
- بعدها أكمل في المحرر: الأوقات، عدد الوحدات، الأسعار، وطريقة احتساب المبيعات القديمة، ثم فعّل الاختيار.
