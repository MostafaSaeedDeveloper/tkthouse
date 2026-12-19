<?php

namespace Tests\Support;

use App\Models\Customer;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StayPeriod;
use App\Models\StayRate;
use App\Models\StayUnit;
use App\Models\StayUnitType;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * TEST / LOCAL FIXTURES ONLY. Nothing here is production data: the After Hours fixture imitates the shape of the real event
 * (three accommodation products and six ordinary tickets) with invented ids, orders, buyers and stock so the reconciliation can be
 * exercised end to end. Times 14:00 / 12:00 and 10 units per type are illustrative test values, not facts.
 */
final class StayFixtures
{
    /** A ready-to-sell standalone accommodation listing: Night 1, Night 2, Full stay; Hut (2 units), Tent (1 unit). */
    public static function listing(array $o = []): array
    {
        $event = new Event(array_merge([
            'name' => 'Forgotten Island', 'slug' => 'forgotten-island-'.Str::lower(Str::random(5)), 'event_date' => '2026-12-31', 'end_date' => '2027-01-02',
            'event_time' => '00:00:00', 'location' => 'Forgotten Island', 'description' => '', 'status' => 'active', 'requires_booking_approval' => false,
            'timezone' => 'Africa/Cairo',
        ], $o));
        $event->forceFill(['event_type' => Event::TYPE_ACCOMMODATION])->save();

        $period = fn (string $key, string $name, string $s, string $e, int $sort) => StayPeriod::create([
            'event_id' => $event->id, 'key' => $key, 'name' => $name, 'starts_at' => $s, 'ends_at' => $e, 'start_date' => substr($s, 0, 10),
            'end_date' => substr($e, 0, 10), 'timezone' => 'Africa/Cairo', 'sales_status' => 'open', 'is_confirmed' => true, 'sort_order' => $sort,
        ]);
        $n1 = $period('night-1', 'Night 1', '2026-12-31 14:00:00', '2027-01-01 12:00:00', 0);
        $n2 = $period('night-2', 'Night 2', '2027-01-01 14:00:00', '2027-01-02 12:00:00', 1);
        $full = $period('full-stay', 'Full stay', '2026-12-31 14:00:00', '2027-01-02 12:00:00', 2);

        $type = fn (string $key, string $name, int $min, int $max, int $units, int $sort) => tap(StayUnitType::create([
            'event_id' => $event->id, 'key' => $key, 'name' => $name, 'capacity_min' => $min, 'capacity_max' => $max, 'inventory_target' => $units,
            'max_per_order' => 10, 'sort_order' => $sort, 'status' => 'on_sale',
        ]), function (StayUnitType $t) use ($units, $event) {
            for ($i = 1; $i <= $units; $i++) {
                StayUnit::create(['event_id' => $event->id, 'stay_unit_type_id' => $t->id, 'code' => strtoupper($t->key).'-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'is_active' => true, 'sort_order' => $i]);
            }
        });
        $hut = $type('hut', 'Hut', 2, 3, $o['_huts'] ?? 2, 0);
        $tent = $type('tent', 'Tent', 2, 2, $o['_tents'] ?? 1, 1);

        foreach ([[$hut, $n1, 2000], [$hut, $n2, 2000], [$hut, $full, 3500], [$tent, $n1, 1500], [$tent, $n2, 1500], [$tent, $full, 2500]] as [$t, $p, $amount]) {
            StayRate::create(['event_id' => $event->id, 'stay_unit_type_id' => $t->id, 'stay_period_id' => $p->id, 'amount' => $amount, 'currency' => 'EGP', 'is_enabled' => true]);
        }

        return compact('event', 'n1', 'n2', 'full', 'hut', 'tent');
    }

    /**
     * After Hours (fixture): 31 Dec 2026 – 2 Jan 2027 at Forgotten Island, three accommodation products and six ordinary tickets,
     * plus historical orders: paid, pending, refunded, partially refunded, a mixed (party + stay) order and a renamed / unlinked line.
     */
    public static function afterHours(): array
    {
        $source = Event::create([
            'name' => 'After Hours', 'slug' => 'after-hours', 'event_date' => '2026-12-31', 'end_date' => '2027-01-02', 'event_time' => '22:00:00',
            'location' => 'Forgotten Island', 'description' => 'New Year on the island.', 'status' => 'active', 'requires_booking_approval' => false,
        ]);
        $mk = fn (string $name, float $price, int $max = 10) => EventTicket::create(['event_id' => $source->id, 'name' => $name, 'price' => $price, 'status' => 'active', 'max_per_order' => $max]);
        $stay = [
            'hut' => $mk('Accommodation — Hut (2–3 pax)', 2000),
            'tent' => $mk('Accommodation — Tent (2 pax)', 1500),
            'large' => $mk('Accommodation — Tent (3–4 pax)', 2500),
        ];
        $ordinary = collect(['Early Bird', 'Regular', 'Late', 'VIP', 'Couple', 'Backstage'])->map(fn ($n, $i) => $mk($n, 800 + 100 * $i, 6));

        $orders = [
            'paid_hut' => self::order($source, 'paid', [[$stay['hut'], 2]]),
            'pending_tent' => self::order($source, 'pending_payment', [[$stay['tent'], 1]]),
            'refunded_large' => self::order($source, 'refunded', [[$stay['large'], 1]]),
            'partial_hut' => self::order($source, 'partially_refunded', [[$stay['hut'], 1]]),
            'mixed' => self::order($source, 'paid', [[$ordinary[1], 2], [$stay['large'], 1]]),
            'party_only' => self::order($source, 'paid', [[$ordinary[0], 3]]),
        ];
        // A historical line without a product link whose snapshot text names a product (renamed / legacy data).
        $orders['unlinked'] = self::order($source, 'paid', [[$stay['tent'], 1]], unlink: true);

        return compact('source', 'stay', 'ordinary', 'orders');
    }

    /** @param list<array{0: EventTicket, 1: int}> $lines */
    public static function order(Event $event, string $status, array $lines, bool $unlink = false): Order
    {
        $user = User::factory()->create();
        $customer = Customer::create(['first_name' => 'Buyer', 'last_name' => Str::random(4), 'email' => Str::lower(Str::random(8)).'@example.test', 'phone' => '+2010'.random_int(10000000, 99999999)]);
        $total = collect($lines)->sum(fn ($l) => $l[0]->price * $l[1]);
        $order = Order::create([
            'customer_id' => $customer->id, 'user_id' => $user->id, 'order_number' => (string) random_int(1000000000, 9999999999), 'status' => 'pending_payment',
            'requires_approval' => false, 'payment_method' => 'fake_card', 'payment_link_token' => Str::random(40), 'payment_timeout_started_at' => now(),
            'payment_timeout_minutes' => 120, 'subtotal_amount' => $total, 'total_amount' => $total,
        ]);
        foreach ($lines as [$ticket, $qty]) {
            $item = OrderItem::create([
                'order_id' => $order->id, 'event_id' => $event->id, 'event_ticket_id' => $unlink ? null : $ticket->id, 'ticket_name' => $event->name.' - '.$ticket->name,
                'ticket_price' => $ticket->price, 'quantity' => $qty, 'line_total' => $ticket->price * $qty,
                'holder_name' => 'Holder', 'holder_email' => 'holder@example.test', 'holder_phone' => '+201000000001',
            ]);
            if (in_array($status, ['paid', 'partially_refunded', 'refunded'], true)) {
                // Existing admission tickets of the old system (left untouched by every accommodation step).
                for ($i = 1; $i <= $qty; $i++) {
                    $number = (string) random_int(100000000000, 999999999999);
                    IssuedTicket::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'uuid' => (string) Str::uuid(), 'ticket_number' => $number,
                        'holder_name' => 'Holder', 'holder_email' => 'holder@example.test', 'ticket_name' => $item->ticket_name, 'ticket_price' => $item->ticket_price, 'seat_index' => $i]);
                    Ticket::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'event_id' => $event->id, 'name' => $item->ticket_name, 'price' => $item->ticket_price,
                        'status' => 'not_checked_in', 'ticket_number' => $number, 'holder_name' => 'Holder', 'holder_email' => 'holder@example.test', 'qr_payload' => $number, 'issued_at' => now()]);
                }
            }
        }
        // Status set quietly: fixtures describe history; they must not trigger issuance or messages.
        $order->forceFill(['status' => $status] + ($status === 'paid' ? ['paid_at' => now()] : []))->saveQuietly();

        return $order->fresh();
    }
}
