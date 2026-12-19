<?php

namespace Tests\Feature;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Accommodation\AfterHoursPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The explicit After Hours seeder and its read-only preview, on a synthetic copy of event #38 in the test database. */
class AfterHoursAccommodationSeederTest extends TestCase
{
    use RefreshDatabase;

    private const NAMES = [
        2725 => ['Day 01 — 31 Dec', 900], 2726 => ['Day 02 — 1 Jan', 900], 2727 => ['Day 01 + Day 02 Pass', 1500],
        2728 => ['Accommodation — Hut (2–3 pax)', 2000], 2729 => ['Accommodation — Tent (2 pax)', 1500], 2730 => ['Accommodation — Tent (3–4 pax)', 2500],
        2731 => ['Couple — Day 01 (31 Dec)', 1700], 2732 => ['Couple — Day 02 (1 Jan)', 1700], 2733 => ['Couple — 2 Days Access', 2800],
    ];

    private function afterHours(array $event = []): Event
    {
        $e = new Event();
        $e->forceFill($event + ['id' => 38, 'name' => 'After Hours', 'slug' => 'after-hours', 'event_date' => '2026-12-31', 'end_date' => '2027-01-02', 'event_time' => '14:00:00', 'location' => 'Forgotten Island', 'description' => '', 'status' => 'active'])->save();
        foreach (self::NAMES as $id => [$name, $price]) {
            $t = new EventTicket();
            $t->forceFill(['id' => $id, 'event_id' => 38, 'name' => $name, 'price' => $price, 'status' => 'active', 'max_per_order' => 10])->save();
        }

        return $e;
    }

    private function sell(int $ticketId, int $qty, string $status = 'paid'): Order
    {
        $customer = Customer::create(['first_name' => 'A', 'last_name' => 'B', 'email' => uniqid('c').'@example.test']);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => (string) random_int(1000000000, 9999999999), 'status' => $status, 'payment_method' => 'fake_card', 'subtotal_amount' => 1, 'total_amount' => 1, 'paid_at' => now()]);
        for ($i = 0; $i < $qty; $i++) {
            OrderItem::create(['order_id' => $order->id, 'event_id' => 38, 'event_ticket_id' => $ticketId, 'ticket_name' => 'After Hours - '.self::NAMES[$ticketId][0], 'ticket_price' => self::NAMES[$ticketId][1], 'quantity' => 1, 'line_total' => self::NAMES[$ticketId][1], 'holder_name' => 'H', 'holder_email' => 'h@example.test']);
        }

        return $order;
    }

    private function snapshot(): array
    {
        return collect(['events', 'event_tickets', 'event_accommodation_periods', 'event_ticket_accommodation_rates', 'orders', 'order_items', 'activity_log'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    public function test_the_preview_identifies_the_event_and_classifies_all_nine_products_without_writing(): void
    {
        $this->afterHours();
        $this->sell(2728, 2);
        $before = $this->snapshot();

        $report = app(AfterHoursPlan::class)->inspect();

        $this->assertSame([], $report['blocking']);
        $this->assertSame($before, $this->snapshot(), 'the preview writes nothing');
        $this->assertCount(9, $report['products']);
        $this->artisan('accommodation:after-hours', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, $this->snapshot(), 'the dry-run command writes nothing');
        $this->artisan('accommodation:after-hours')->assertExitCode(2); // refuses to run without --dry-run
    }

    public function test_the_seeder_prepares_drafts_only_and_never_invents_times_prices_or_inventory(): void
    {
        $this->afterHours();
        $this->seed(\Database\Seeders\AfterHoursAccommodationSeeder::class);

        $event = Event::findOrFail(38);
        $this->assertSame(Event::TYPE_ACCOMMODATION, $event->event_type);
        $this->assertFalse((bool) $event->accommodation_selector_enabled);
        $this->assertSame([2728, 2729, 2730], EventTicket::where('event_id', 38)->where('ticket_category', 'accommodation')->orderBy('id')->pluck('id')->all());
        $this->assertSame(AfterHoursPlan::ADMISSION_IDS, EventTicket::where('event_id', 38)->where('ticket_category', 'admission')->orderBy('id')->pluck('id')->all());
        foreach (AfterHoursPlan::ACCOMMODATION as $id => [$min, $max]) {
            $t = EventTicket::find($id);
            $this->assertSame([$min, $max, null, (float) self::NAMES[$id][1]], [$t->minimum_guests, $t->maximum_guests, $t->accommodation_inventory, (float) $t->price]);
        }
        $periods = AccommodationPeriod::where('event_id', 38)->orderBy('sort_order')->get();
        $this->assertSame(['Night 1', 'Night 2', 'Full Stay'], $periods->pluck('name')->all());
        $this->assertTrue($periods->every(fn ($p) => $p->needs_confirmation && ! $p->isSellable()), 'times are not invented: every stay is a draft');
        $this->assertSame(9, AccommodationRate::count());
        $this->assertTrue(AccommodationRate::all()->every(fn ($r) => ! $r->is_enabled && $r->price === null), 'prices are not invented');
        $this->assertSame(9, EventTicket::where('event_id', 38)->count());
    }

    public function test_running_twice_is_idempotent_and_keeps_admin_edits(): void
    {
        $this->afterHours();
        $this->seed(\Database\Seeders\AfterHoursAccommodationSeeder::class);

        // The admin then completes the setup in the editor.
        AccommodationPeriod::where('event_id', 38)->where('name', 'Night 1')->update(['name' => 'First Night', 'needs_confirmation' => false]);
        EventTicket::whereKey(2728)->update(['accommodation_inventory' => 12, 'minimum_guests' => 1]);
        AccommodationRate::query()->update(['price' => 999, 'is_enabled' => true]);
        EventTicket::whereKey(2726)->update(['ticket_category' => 'accommodation']); // even a re-classification is the admin's call
        $edited = $this->snapshot();

        $this->seed(\Database\Seeders\AfterHoursAccommodationSeeder::class);

        $this->assertSame($edited, $this->snapshot());
    }

    public function test_a_mismatched_event_or_a_foreign_ticket_blocks_and_changes_nothing(): void
    {
        $this->afterHours(['location' => 'Somewhere Else']);
        $before = $this->snapshot();
        $this->assertNotEmpty(app(AfterHoursPlan::class)->inspect()['blocking']);
        $this->artisan('accommodation:after-hours', ['--dry-run' => true])->assertFailed();

        try {
            $this->seed(\Database\Seeders\AfterHoursAccommodationSeeder::class);
            $this->fail('the seeder must refuse an event it cannot verify');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('nothing was changed', $e->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_ticket_of_another_event_is_reported_and_not_modified(): void
    {
        $this->afterHours();
        $other = Event::create(['name' => 'Other', 'event_date' => '2026-10-01', 'event_time' => '20:00:00', 'location' => 'X', 'description' => '', 'status' => 'active']);
        EventTicket::whereKey(2729)->update(['event_id' => $other->id]);

        $report = app(AfterHoursPlan::class)->inspect();
        $this->assertTrue(collect($report['blocking'])->contains(fn ($b) => str_contains($b, '#2729')));
        $this->expectException(\RuntimeException::class);
        try {
            app(AfterHoursPlan::class)->apply();
        } finally {
            $this->assertNull(EventTicket::find(2729)->minimum_guests);
            $this->assertSame(0, AccommodationPeriod::count());
        }
    }

    public function test_existing_sales_are_reported_and_kept_as_whole_event_commitments(): void
    {
        $this->afterHours();
        $this->sell(2729, 3);
        $this->sell(2729, 1, 'canceled');
        $this->sell(2725, 2);

        $report = app(AfterHoursPlan::class)->inspect();
        $this->assertNotEmpty($report['sales']);
        $this->assertNotEmpty($report['commitments']);

        $this->seed(\Database\Seeders\AfterHoursAccommodationSeeder::class);
        $this->assertSame(3, app(\App\Services\Accommodation\AccommodationInventory::class)->legacyUnits(EventTicket::find(2729)));
        $this->assertSame(6, OrderItem::count(), 'sales are never modified');
        $this->assertSame(0, OrderItem::whereNotNull('ticket_category')->count(), 'historical items are not re-stamped');
    }
}
