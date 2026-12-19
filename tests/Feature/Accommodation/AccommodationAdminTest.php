<?php

namespace Tests\Feature\Accommodation;

use App\Models\Event;
use App\Models\StayActivity;
use App\Models\StayReservation;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Accommodation\StayInventory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Admin access, front desk actions (never touching admission tickets), read-only voucher route, event type guard. */
class AccommodationAdminTest extends TestCase
{
    use RefreshDatabase;

    private array $l;
    private StayReservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->l = StayFixtures::listing();
        $order = StayFixtures::order($this->l['event'], 'paid', []);
        $item = $order->items()->create(['event_id' => $this->l['event']->id, 'ticket_name' => 'Hut · Night 1', 'ticket_price' => 2000, 'quantity' => 1,
            'line_total' => 2000, 'item_type' => 'stay', 'holder_name' => 'H', 'holder_email' => 'h@example.test', 'holder_phone' => '+201000000001']);
        $rate = \App\Models\StayRate::where('stay_unit_type_id', $this->l['hut']->id)->where('stay_period_id', $this->l['n1']->id)->first();
        DB::transaction(fn () => app(StayInventory::class)->holdForOrder($order, $this->l['event'], $this->l['n1'], [['type' => $this->l['hut'], 'item' => $item, 'unit_index' => 1, 'rate' => $rate]], now()->addHour()));
        app(StayInventory::class)->confirmForPaidOrder($order);
        $this->r = StayReservation::firstOrFail();
    }

    private function staff(array $perms): User
    {
        foreach ($perms as $p) {
            \Spatie\Permission\Models\Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create(), fn ($u) => $u->givePermissionTo($perms));
    }

    public function test_pages_need_the_accommodation_permissions(): void
    {
        $this->actingAs($this->staff(['dashboard.view']))->get(route('admin.accommodation.index'))->assertForbidden();

        $viewer = $this->staff(['accommodation.view']);
        $this->actingAs($viewer)->get(route('admin.accommodation.index'))->assertOk();
        $this->actingAs($viewer)->get(route('admin.accommodation.bookings'))->assertOk()->assertSee($this->r->booking_reference);
        $this->actingAs($viewer)->get(route('admin.accommodation.reservations.show', $this->r))->assertOk()->assertSee('HUT-01');
        $this->actingAs($viewer)->get(route('admin.accommodation.setup', $this->l['event']))->assertOk(); // read-only for viewers
        $this->actingAs($viewer)->post(route('admin.accommodation.rates', $this->l['event']), [])->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.accommodation.review', $this->l['event']))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.accommodation.reservations.transition', $this->r), ['action' => 'check_in'])->assertForbidden();

        $manager = $this->staff(['accommodation.view', 'accommodation.manage']);
        $this->actingAs($manager)->get(route('admin.accommodation.setup', $this->l['event']))->assertOk()->assertSee('Night 1');
    }

    public function test_listing_visibility_follows_the_managed_events_scope(): void
    {
        $other = StayFixtures::listing();
        $staff = $this->staff(['accommodation.view', 'accommodation.manage']);
        DB::table('user_managed_events')->insert(['user_id' => $staff->id, 'event_id' => $other['event']->id]);

        $this->actingAs($staff)->get(route('admin.accommodation.reservations.show', $this->r))->assertNotFound();
        $this->actingAs($staff)->get(route('admin.accommodation.setup', $this->l['event']))->assertNotFound();
        $this->actingAs($staff)->get(route('admin.accommodation.setup', $other['event']))->assertOk();
    }

    public function test_check_in_and_out_are_recorded_once_and_never_touch_admission_tickets(): void
    {
        // An admission ticket of another event (e.g. the party itself): it must stay exactly as it is.
        $party = StayFixtures::afterHours();
        $before = Ticket::orderBy('id')->get()->toArray();
        $desk = $this->staff(['accommodation.view', 'accommodation.operate']);

        $this->actingAs($desk)->post(route('admin.accommodation.reservations.transition', $this->r), ['action' => 'check_in'])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(StayReservation::CHECKED_IN, $this->r->fresh()->status);
        $this->assertNotNull($this->r->fresh()->checked_in_at);

        $this->actingAs($desk)->post(route('admin.accommodation.reservations.transition', $this->r), ['action' => 'check_in'])->assertSessionHasErrors('action');
        $this->assertSame(1, StayActivity::where('stay_reservation_id', $this->r->id)->where('action', 'check_in')->count());

        $this->actingAs($desk)->post(route('admin.accommodation.reservations.transition', $this->r), ['action' => 'check_out'])->assertSessionHas('success');
        $this->assertSame(StayReservation::CHECKED_OUT, $this->r->fresh()->status);
        // Cancelling needs the manage permission.
        $this->actingAs($desk)->post(route('admin.accommodation.reservations.transition', $this->r), ['action' => 'cancel'])->assertForbidden();

        $this->assertSame($before, Ticket::orderBy('id')->get()->toArray());
    }

    public function test_the_voucher_qr_route_is_read_only_and_not_an_admission_code(): void
    {
        $desk = $this->staff(['accommodation.view', 'accommodation.operate']);
        $this->assertStringStartsWith('stay_', $this->r->voucher_token);

        $this->actingAs($desk)->get(route('admin.accommodation.voucher', $this->r->voucher_token))->assertRedirect(route('admin.accommodation.reservations.show', $this->r));
        $this->assertSame(StayReservation::CONFIRMED, $this->r->fresh()->status);
        $this->assertNull($this->r->fresh()->checked_in_at);
        // The admission ticket lookup does not know booking references or voucher tokens.
        $this->assertFalse(Ticket::where('qr_payload', $this->r->voucher_token)->orWhere('ticket_number', $this->r->booking_reference)->exists());
    }

    public function test_the_event_type_cannot_change_once_stay_data_exists(): void
    {
        $admin = $this->staff(['events.create', 'events.update', 'accommodation.view', 'accommodation.manage']);
        $event = $this->l['event'];

        $this->actingAs($admin)->put(route('admin.events.update', $event), [
            'name' => $event->name, 'event_type' => 'standard', 'event_date' => '2026-12-31', 'event_time' => '20:00', 'location' => $event->location, 'status' => 'draft',
            'requires_booking_approval' => 0,
        ])->assertSessionHasErrors();
        $this->assertSame(Event::TYPE_ACCOMMODATION, $event->fresh()->event_type);
    }

    public function test_a_new_accommodation_event_starts_as_draft_and_opens_setup(): void
    {
        $admin = $this->staff(['events.create', 'events.update', 'accommodation.view', 'accommodation.manage']);

        $payload = ['name' => 'Desert Camp', 'event_type' => 'accommodation', 'event_date' => '2027-02-01', 'end_date' => '2027-02-03', 'location' => 'Siwa',
            'timezone' => 'Africa/Cairo', 'requires_booking_approval' => 0];

        // It cannot go live before periods, units and rates exist.
        $this->actingAs($admin)->post(route('admin.events.store'), $payload + ['status' => 'active'])->assertSessionHasErrors('status');
        $this->assertFalse(Event::where('name', 'Desert Camp')->exists());

        $response = $this->actingAs($admin)->post(route('admin.events.store'), $payload + ['status' => 'draft']);
        $response->assertSessionHasNoErrors();
        $event = Event::where('name', 'Desert Camp')->firstOrFail();
        $response->assertRedirect(route('admin.accommodation.setup', $event));
        $this->assertTrue($event->isAccommodation());
        $this->assertSame(0, $event->tickets()->count());
        $this->assertSame('draft', $event->status);
    }
}
