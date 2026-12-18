# 05 — Digital tickets

Goal: the app shows **the same tickets the website shows**, with the same rules, decided by the server. The app adds no business logic: it renders `status` and `qr.state` and draws the QR on-device only when the server sends a payload.

## Data sources (unchanged)
- `issued_tickets`: the customer-facing ticket (uuid, holder, ticket_name, price, order and item).
- `tickets`: the scanner-facing row (status `not_checked_in`/`checked_in`/`canceled`, `qr_payload`, `checked_in_at`), joined by `ticket_number`.
- `payment_refund_tickets`: refund-canceled tickets (`Ticket::isRefundCanceled()`).
- Presentation lives in `App\Services\Mobile\MobileTicketPresenter`, which mirrors `CustomerPortal::ticketBadge()` and `qrVisible()`.

## Who can see a ticket

| Relationship | Rule (server) | List | Detail + QR |
|---|---|---|---|
| Buyer | Order belongs to the user (`Order::ownedByCustomer`, not `owner_unverified`), order is `paid` or `partially_refunded` | ✅ | ✅ |
| Holder (gifted) | `holder_email` equals the user's e-mail **and that e-mail is verified** | ✅ | ✅ (holders see only their own ticket, not the rest of the order) |
| Unverified holder | E-mail not verified | ❌ | ❌ (404) |
| Anyone else | — | ❌ | ❌ (404, never 403, so ownership is not revealed) |
| Staff token | Rejected by `EnsureApiCustomer` | ❌ | ❌ |

`relationship` is returned (`["buyer"]`, `["holder"]` or both). The app labels gifted tickets "Assigned to you".

### Multiple tickets
One `issued_tickets` row per attendee (seat). An order of N people yields N tickets, each with its own holder, status and QR. The buyer sees all of them. Each holder sees their own.

### Guest orders and claiming
- Guest orders (placed without signing in) appear once the guest proves the e-mail: OTP login (website or app) calls `GuestOrderAccess::releaseFor()`, exactly as the website does.
- Legacy orders on the user's verified e-mail are included by the ownership scope.
- **Planned:** `POST /me/tickets/claim` sends a code to the holder e-mail and, once verified, adds that e-mail to the account. It never moves tickets between people.

### No holder changes
There is **no** customer API to change a ticket's holder (name, e-mail or phone) and none is planned. Holder changes remain a staff action in the admin, because the name is checked at the door.

## Ticket status

| `status` | Source | QR |
|---|---|---|
| `valid` | Scanner row `not_checked_in`, event not ended | Visible (on `main`) |
| `used` | Scanner row `checked_in` (`checked_in_at` set) | Hidden (`reason: used`) |
| `canceled` | Ticket badge "Canceled" (`CustomerPortal::ticketBadge`) | Hidden (`reason: canceled`) |
| `refunded` | Refund-canceled (`isRefundCanceled()`), including tickets canceled by a **partial** refund while the order stays `partially_refunded` | Hidden (`reason: refunded`) |
| `event_ended` | Event ended, ticket not used | **Still visible**, exactly as the website (`CustomerPortal::qrVisible` hides only canceled and checked-in tickets). Product decision pending: hide after the event? |

Partial refunds: only the refunded seats become `refunded`. The rest of the order's tickets stay `valid`.

## QR states

| `qr.state` | Meaning | Today on `main` | App UI |
|---|---|---|---|
| `visible` | Show at entrance. `payload` included (single-ticket endpoint only). | Default for valid tickets | QR drawn on-device (`qr_flutter`), white quiet zone, "Show this QR code at the entrance" |
| `unavailable` | Not shown (used, canceled or refunded; `reason` = status) | Yes | Icon and explanation per status |
| `locked` | Exists, but not revealed yet (no date) | **Reserved** — not returned until the QR-schedule work lands | Lock and "Your QR code will appear here closer to the event" |
| `scheduled` | Revealed automatically at `available_at` | **Reserved** (the `gallant-turing` branch shows QRs from the day before the event) | Same as locked, plus the time once `available_at` is sent |

The presenter is the single place to switch on scheduling: when the schedule work is merged, `qrState()` returns `scheduled` with `available_at`, and older app versions already handle it.

### Entry availability
The app never decides entry. The scanner validates `tickets.qr_payload` against the database at the door. The app only displays.

### Legacy tickets
Tickets issued before `order_item.event_id` existed are matched to their event by name (`MobileTicketPresenter::event()` falls back to `ticket_name` → event name). If no event matches, the ticket still shows with its ticket type and holder, and `event` is `null`.

## Security
- Lists never include `ticket_number` or `qr.payload`. Only `GET /me/tickets/{uuid}` does, for an owner, when visible.
- The app logger redacts `payload` and `ticket_number`. The QR is never cached to disk by the app and never sent to a third-party renderer.
- **Pre-existing critical risks** (see `01-current-system-audit.md`, S1–S3): predictable ticket numbers used as QR payloads, the unauthenticated `/t/{ticketNumber}` PDF link, and the third-party QR renderer. The mobile API does not widen them (UUIDs in URLs, ownership checks, no PDF link), but they should be fixed on the website side before wide app adoption.
