<?php

namespace Tests\Support;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Synthetic accommodation fixtures (test database only). Dates are far in the future and purely illustrative. */
trait BuildsAccommodation
{
    protected Event $accEvent;
    protected AccommodationPeriod $night1;
    protected AccommodationPeriod $night2;
    protected AccommodationPeriod $fullStay;
    protected EventTicket $hut;
    protected EventTicket $dayPass;

    protected function buildAccommodationEvent(array $eventOverrides = [], int $huts = 10): Event
    {
        $this->accEvent = Event::create(array_merge([
            'name' => 'Island Fest', 'event_date' => '2030-12-31', 'end_date' => '2031-01-02', 'event_time' => '14:00:00',
            'location' => 'Test Island', 'description' => '', 'status' => 'active', 'requires_booking_approval' => true,
            'event_type' => Event::TYPE_ACCOMMODATION,
        ], $eventOverrides));
        $this->accEvent->forceFill(['accommodation_selector_enabled' => true])->save();

        $this->night1 = $this->period('Night 1', '2030-12-31 14:00', '2031-01-01 12:00', 0);
        $this->night2 = $this->period('Night 2', '2031-01-01 14:00', '2031-01-02 12:00', 1);
        $this->fullStay = $this->period('Full Stay', '2030-12-31 14:00', '2031-01-02 12:00', 2);

        $this->dayPass = EventTicket::create(['event_id' => $this->accEvent->id, 'name' => 'Day Pass', 'price' => 500, 'status' => 'active', 'max_per_order' => 6]);
        $this->hut = $this->accommodationTicket('Hut', $huts, [2000, 2000, 3500]);

        return $this->accEvent;
    }

    protected function period(string $name, string $in, string $out, int $sort): AccommodationPeriod
    {
        return AccommodationPeriod::create(['event_id' => $this->accEvent->id, 'name' => $name, 'check_in_at' => Carbon::parse($in), 'check_out_at' => Carbon::parse($out), 'is_active' => true, 'sort_order' => $sort]);
    }

    /** @param array<int, float|null> $prices Night 1, Night 2, Full Stay (null = disabled) */
    protected function accommodationTicket(string $name, int $units, array $prices, array $o = []): EventTicket
    {
        $ticket = EventTicket::create(array_merge([
            'event_id' => $this->accEvent->id, 'name' => $name, 'price' => 2000, 'status' => 'active', 'max_per_order' => 10,
            'ticket_category' => EventTicket::ACCOMMODATION, 'minimum_guests' => 2, 'maximum_guests' => 3, 'accommodation_inventory' => $units,
        ], $o));
        foreach ([$this->night1, $this->night2, $this->fullStay] as $i => $p) {
            AccommodationRate::create(['event_ticket_id' => $ticket->id, 'accommodation_period_id' => $p->id, 'price' => $prices[$i] ?? null, 'is_enabled' => ($prices[$i] ?? null) !== null]);
        }

        return $ticket;
    }

    /** An existing booking of $qty units, as checkout stores it (one item per unit). */
    protected function bookStay(EventTicket $ticket, AccommodationPeriod $p, int $qty, string $status = 'paid', array $orderOverrides = []): Order
    {
        $customer = Customer::create(['first_name' => 'Stay', 'last_name' => 'Guest', 'email' => 'stay'.Str::random(6).'@example.test']);
        $order = Order::create(array_merge([
            'customer_id' => $customer->id, 'order_number' => (string) random_int(1000000000, 9999999999), 'status' => $status,
            'payment_method' => 'fake_card', 'payment_timeout_started_at' => now(), 'payment_timeout_minutes' => 30,
            'subtotal_amount' => 0, 'total_amount' => 0, 'paid_at' => $status === 'paid' ? now() : null,
        ], $orderOverrides));
        for ($i = 0; $i < $qty; $i++) {
            OrderItem::create([
                'order_id' => $order->id, 'event_id' => $ticket->event_id, 'event_ticket_id' => $ticket->id, 'ticket_name' => $this->accEvent->name.' - '.$ticket->name,
                'ticket_price' => 1, 'quantity' => 1, 'line_total' => 1, 'holder_name' => 'Holder', 'holder_email' => 'h@example.test',
                'ticket_category' => EventTicket::ACCOMMODATION, 'accommodation_period_id' => $p->id,
                'accommodation_check_in_at' => $p->check_in_at, 'accommodation_check_out_at' => $p->check_out_at,
                'accommodation_snapshot' => ['period_name' => $p->name, 'check_in_at' => $p->check_in_at->toIso8601String(), 'check_out_at' => $p->check_out_at->toIso8601String(), 'nights' => $p->nights()],
            ]);
        }

        return $order;
    }

    protected function encodeCart(array $rows): string
    {
        return rtrim(strtr(base64_encode(json_encode($rows)), '+/', '-_'), '=');
    }
}
