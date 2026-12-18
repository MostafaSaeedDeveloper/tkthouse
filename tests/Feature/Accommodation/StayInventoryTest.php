<?php

namespace Tests\Feature\Accommodation;

use App\Models\Order;
use App\Models\StayReservation;
use App\Services\Accommodation\StayInventory;
use App\Services\Accommodation\StaySelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Night overlap, all-or-nothing allocation, hold expiry and payment confirmation. Fixture data only. */
class StayInventoryTest extends TestCase
{
    use RefreshDatabase;

    private StayInventory $inv;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->inv = app(StayInventory::class);
    }

    private function hold(array $l, $period, array $types, ?\Carbon\CarbonInterface $expires = null): Order
    {
        $order = StayFixtures::order($l['event'], 'pending_payment', []);
        $lines = [];
        foreach ($types as $i => $type) {
            $item = $order->items()->create(['event_id' => $l['event']->id, 'ticket_name' => $type->name, 'ticket_price' => 1, 'quantity' => 1, 'line_total' => 1, 'item_type' => 'stay', 'holder_name' => 'Holder', 'holder_email' => 'h@example.test', 'holder_phone' => '+201000000001']);
            $lines[] = ['type' => $type, 'item' => $item, 'unit_index' => 1, 'rate' => \App\Models\StayRate::where('stay_unit_type_id', $type->id)->where('stay_period_id', $period->id)->first()];
        }
        DB::transaction(fn () => $this->inv->holdForOrder($order, $l['event'], $period, $lines, $expires ?? now()->addHour()));

        return $order;
    }

    public function test_full_stay_blocks_both_nights_and_nights_do_not_block_each_other(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);

        $this->hold($l, $l['n1'], [$l['hut']]);
        $this->assertSame(0, $this->inv->availability($l['event'], $l['n1'])[$l['hut']->id] ?? 0);
        $this->assertSame(0, $this->inv->availability($l['event'], $l['full'])[$l['hut']->id] ?? 0);
        // Night 2 starts after Night 1 ends (12:00 → 14:00): adjacent stays never overlap.
        $this->assertSame(1, $this->inv->availability($l['event'], $l['n2'])[$l['hut']->id] ?? 0);

        $this->hold($l, $l['n2'], [$l['hut']]);
        $this->assertSame(1, StayReservation::where('stay_unit_type_id', $l['hut']->id)->distinct()->count('stay_unit_id')); // the same unit, two consecutive nights
    }

    public function test_a_full_stay_hold_blocks_a_single_night(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $this->hold($l, $l['full'], [$l['hut']]);

        foreach (['n1', 'n2'] as $p) {
            $this->assertSame(0, $this->inv->availability($l['event'], $l[$p])[$l['hut']->id] ?? 0);
        }
        $this->expectException(ValidationException::class);
        $this->hold($l, $l['n2'], [$l['hut']]);
    }

    public function test_allocation_is_all_or_nothing(): void
    {
        $l = StayFixtures::listing(['_huts' => 2, '_tents' => 1]);
        $this->hold($l, $l['n1'], [$l['tent']]); // the only tent

        try {
            $this->hold($l, $l['n1'], [$l['hut'], $l['tent']]);
            $this->fail('Expected the second order to be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Tent is fully booked for Night 1', collect($e->errors())->flatten()->first());
        }
        // No hut was taken by the refused order.
        $this->assertSame(2, $this->inv->availability($l['event'], $l['n1'])[$l['hut']->id]);
    }

    public function test_expired_holds_stop_blocking_and_are_marked_once(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $order = $this->hold($l, $l['n1'], [$l['hut']], now()->addMinutes(5));
        $this->travel(6)->minutes();

        $this->assertSame(1, $this->inv->availability($l['event'], $l['n1'])[$l['hut']->id]);
        $this->assertSame(1, $this->inv->expireLapsedHolds());
        $this->assertSame(0, $this->inv->expireLapsedHolds());
        $this->assertSame(StayReservation::EXPIRED, StayReservation::where('order_id', $order->id)->value('status'));
        $this->assertSame(1, \App\Models\StayActivity::where('order_id', $order->id)->where('action', 'hold_expired')->count());
    }

    public function test_release_touches_only_held_rows_of_that_order(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $a = $this->hold($l, $l['n1'], [$l['hut']]);
        $b = $this->hold($l, $l['n1'], [$l['hut']]);

        $this->assertSame(1, $this->inv->releaseHolds($a, 'cancelled'));
        $this->assertSame(0, $this->inv->releaseHolds($a, 'cancelled'));
        $this->assertSame(StayReservation::HELD, StayReservation::where('order_id', $b->id)->value('status'));
    }

    public function test_confirmation_is_idempotent_and_reacquires_a_lapsed_hold(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $order = $this->hold($l, $l['n1'], [$l['hut']], now()->addMinute());
        $this->travel(2)->minutes();
        $this->inv->expireLapsedHolds();

        $first = $this->inv->confirmForPaidOrder($order);
        $this->assertSame(['confirmed' => 0, 'reacquired' => 1, 'conflicts' => 0], $first);
        $ref = StayReservation::where('order_id', $order->id)->value('booking_reference');

        $this->assertSame(['confirmed' => 0, 'reacquired' => 0, 'conflicts' => 0], $this->inv->confirmForPaidOrder($order));
        $this->assertSame($ref, StayReservation::where('order_id', $order->id)->value('booking_reference'));
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_id', $order->id)->value('status'));
    }

    public function test_a_late_payment_without_free_units_becomes_a_conflict_not_an_overbooking(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $late = $this->hold($l, $l['n1'], [$l['hut']], now()->addMinute());
        $this->travel(2)->minutes();
        $other = $this->hold($l, $l['full'], [$l['hut']]);
        $this->inv->confirmForPaidOrder($other);

        $this->assertSame(1, $this->inv->confirmForPaidOrder($late)['conflicts']);
        $row = StayReservation::where('order_id', $late->id)->first();
        $this->assertSame(StayReservation::CONFLICT, $row->status);
        $this->assertNull($row->stay_unit_id);
        $this->assertSame(1, StayReservation::whereIn('status', StayReservation::BLOCKING)->count());
    }

    public function test_selection_rejects_cross_event_disabled_rates_limits_and_closed_listings(): void
    {
        $l = StayFixtures::listing();
        $other = StayFixtures::listing();
        $sel = app(StaySelection::class);
        $enc = fn ($p, $u) => rtrim(strtr(base64_encode(json_encode(['period' => $p, 'units' => $u])), '+/', '-_'), '=');

        // A valid selection prices one unit for the whole period (never per guest / night).
        $ok = $sel->fromEncoded($l['event'], $enc($l['full']->id, [$l['hut']->id => 2]));
        $this->assertCount(2, $ok['units']);
        $this->assertSame(3500.0, $ok['units'][0]['ticket_price']);

        $refused = function (callable $f, string $needle) {
            try {
                $f();
                $this->fail('Expected a refusal: '.$needle);
            } catch (ValidationException $e) {
                $this->assertStringContainsString($needle, collect($e->errors())->flatten()->first());
            }
        };
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($other['n1']->id, [$l['hut']->id => 1])), 'no longer available');
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($l['n1']->id, [$other['hut']->id => 1])), 'not available');
        $refused(fn () => $sel->fromEncoded($l['event'], 'not-base64!!'), 'Invalid booking data');
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($l['n1']->id, [$l['tent']->id => 2])), 'Only 1 Tent left');

        \App\Models\StayRate::where('stay_unit_type_id', $l['tent']->id)->where('stay_period_id', $l['n1']->id)->update(['is_enabled' => false]);
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($l['n1']->id, [$l['tent']->id => 1])), 'not available');

        $l['hut']->update(['max_per_order' => 1]);
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($l['n1']->id, [$l['hut']->id => 2])), 'Maximum 1 Hut');

        $l['event']->forceFill(['stay_sales_paused_at' => now()])->save();
        $refused(fn () => $sel->fromEncoded($l['event'], $enc($l['n1']->id, [$l['hut']->id => 1])), 'closed');
    }
}
