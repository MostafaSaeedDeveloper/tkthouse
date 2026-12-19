<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsAccommodation;
use Tests\TestCase;

/** The event editor: event type, stay periods, accommodation fields on the existing ticket rows, and the selector switch. */
class AccommodationEditorTest extends TestCase
{
    use BuildsAccommodation;
    use RefreshDatabase;

    private function admin(): User
    {
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        foreach (['events.create', 'events.update'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create(), fn ($u) => $u->givePermissionTo(['events.create', 'events.update']));
    }

    private function form(Event $event, array $extra = []): array
    {
        return $extra + [
            'name' => $event->name, 'event_date' => $event->event_date->toDateString(), 'end_date' => $event->end_date?->toDateString(),
            'event_time' => '14:00', 'location' => $event->location, 'status' => 'active', 'requires_booking_approval' => 1,
        ];
    }

    private function ticketRow(EventTicket $t, array $extra = []): array
    {
        return $extra + ['id' => $t->id, 'name' => $t->name, 'price' => (string) $t->price, 'status' => $t->status, 'color' => '#0d6efd', 'max_per_order' => $t->max_per_order ?? 10, 'is_couple' => 0];
    }

    private function periodsJson(array $periods, array $removed = []): string
    {
        return json_encode(['periods' => $periods, 'removed' => $removed]);
    }

    /** A standard event with one paid, issued admission order: the history the conversion must not touch. */
    private function standardEventWithHistory(): array
    {
        $event = Event::create(['name' => 'Beach Days', 'event_date' => '2030-07-01', 'end_date' => '2030-07-03', 'event_time' => '14:00:00', 'location' => 'Coast', 'description' => '', 'status' => 'active', 'requires_booking_approval' => true]);
        $pass = EventTicket::create(['event_id' => $event->id, 'name' => 'Pass', 'price' => 500, 'status' => 'active', 'max_per_order' => 6]);
        $camp = EventTicket::create(['event_id' => $event->id, 'name' => 'Camp Tent', 'price' => 1500, 'status' => 'active', 'max_per_order' => 4]);
        $customer = Customer::create(['first_name' => 'Old', 'last_name' => 'Buyer', 'email' => 'old@example.test']);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => '1111111111', 'status' => 'paid', 'payment_method' => 'fake_card', 'subtotal_amount' => 500, 'total_amount' => 500, 'paid_at' => now()]);
        $item = OrderItem::create(['order_id' => $order->id, 'event_id' => $event->id, 'event_ticket_id' => $pass->id, 'ticket_name' => 'Beach Days - Pass', 'ticket_price' => 500, 'quantity' => 1, 'line_total' => 500, 'holder_name' => 'Old Buyer', 'holder_email' => 'old@example.test']);
        $issued = IssuedTicket::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'uuid' => 'old-uuid-0001', 'ticket_number' => '00000099901', 'holder_name' => 'Old Buyer', 'holder_email' => 'old@example.test', 'ticket_name' => 'Beach Days - Pass', 'ticket_price' => 500, 'seat_index' => 1]);

        return [$event, $pass, $camp, $order, $item, $issued];
    }

    public function test_a_standard_event_with_orders_converts_without_touching_its_history(): void
    {
        [$event, $pass, $camp, $order, $item, $issued] = $this->standardEventWithHistory();
        $before = [$event->id, $event->slug, $pass->id, $camp->id, $order->only(['status', 'total_amount', 'order_number']), $item->fresh()->toArray(), $issued->fresh()->only(['uuid', 'ticket_number', 'ticket_name'])];

        $periods = $this->periodsJson([
            ['key' => 'n1', 'name' => 'Night 1', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00', 'is_active' => true],
            ['key' => 'full', 'name' => 'Full Stay', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-03', 'check_out_time' => '12:00', 'is_active' => true],
        ]);
        $this->actingAs($this->admin())->put(route('admin.events.update', $event), $this->form($event, [
            'event_type' => 'accommodation', 'accommodation_periods_json' => $periods,
            'tickets' => [
                $this->ticketRow($pass, ['ticket_category' => 'admission']),
                $this->ticketRow($camp, ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 2, 'accommodation_inventory' => 12,
                    'accommodation_rates' => json_encode([['period_key' => 'n1', 'price' => '1500', 'enabled' => true], ['period_key' => 'full', 'price' => '2500', 'enabled' => true]])]),
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $event->refresh();
        $this->assertSame(Event::TYPE_ACCOMMODATION, $event->event_type);
        $this->assertFalse((bool) $event->accommodation_selector_enabled, 'converting never switches the stay selector on');
        $this->assertSame($before, [$event->id, $event->slug, $pass->id, $camp->id, $order->fresh()->only(['status', 'total_amount', 'order_number']), $item->fresh()->toArray(), $issued->fresh()->only(['uuid', 'ticket_number', 'ticket_name'])]);
        $this->assertSame(['Night 1', 'Full Stay'], AccommodationPeriod::where('event_id', $event->id)->orderBy('sort_order')->pluck('name')->all());
        $camp->refresh();
        $this->assertSame([EventTicket::ACCOMMODATION, 2, 2, 12, 1500.0], [$camp->ticket_category, $camp->minimum_guests, $camp->maximum_guests, $camp->accommodation_inventory, (float) $camp->price]);
        $this->assertSame([1500.0, 2500.0], AccommodationRate::where('event_ticket_id', $camp->id)->orderBy('price')->pluck('price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame(EventTicket::ADMISSION, $pass->fresh()->ticket_category);
        $this->assertSame(2, EventTicket::where('event_id', $event->id)->count());
    }

    public function test_period_validation_errors_are_shown_and_nothing_is_saved(): void
    {
        [$event, $pass] = $this->standardEventWithHistory();
        $admin = $this->actingAs($this->admin());
        $bad = fn (array $periods) => $admin->put(route('admin.events.update', $event), $this->form($event, ['event_type' => 'accommodation', 'accommodation_periods_json' => $this->periodsJson($periods), 'tickets' => [$this->ticketRow($pass)]]));

        $bad([['name' => 'Night 1', 'check_in_date' => '2030-07-02', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00']])->assertSessionHasErrors();
        $p = ['check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00'];
        $bad([['name' => 'Night 1'] + $p, ['name' => 'night 1', 'check_out_date' => '2030-07-03'] + $p])->assertSessionHasErrors();
        $bad([['name' => 'Night 1'] + $p, ['name' => 'Copy'] + $p])->assertSessionHasErrors();
        $bad([['name' => ''] + $p])->assertSessionHasErrors();

        $this->assertSame(0, AccommodationPeriod::count());
        $this->assertSame(Event::TYPE_STANDARD, $event->fresh()->event_type ?: Event::TYPE_STANDARD);
    }

    public function test_overlapping_periods_are_allowed_and_a_missing_time_is_kept_as_a_draft(): void
    {
        [$event, $pass] = $this->standardEventWithHistory();
        $this->actingAs($this->admin())->put(route('admin.events.update', $event), $this->form($event, ['event_type' => 'accommodation', 'tickets' => [$this->ticketRow($pass)], 'accommodation_periods_json' => $this->periodsJson([
            ['name' => 'Night 1', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00'],
            ['name' => 'Full Stay', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-03', 'check_out_time' => '12:00'],
            ['name' => 'Night 2', 'check_in_date' => '2030-07-02', 'check_in_time' => '', 'check_out_date' => '2030-07-03', 'check_out_time' => ''],
        ])]))->assertSessionHasNoErrors();

        $draft = AccommodationPeriod::where('name', 'Night 2')->firstOrFail();
        $this->assertTrue($draft->needs_confirmation);
        $this->assertFalse($draft->isSellable());
        $this->assertTrue(AccommodationPeriod::where('name', 'Full Stay')->firstOrFail()->isSellable());
    }

    public function test_the_selector_cannot_be_switched_on_until_the_setup_is_complete(): void
    {
        [$event, $pass, $camp] = $this->standardEventWithHistory();
        $admin = $this->actingAs($this->admin());
        $periods = $this->periodsJson([['key' => 'n1', 'name' => 'Night 1', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00']]);

        // No inventory and no price yet: refused, with the reason.
        $admin->put(route('admin.events.update', $event), $this->form($event, ['event_type' => 'accommodation', 'accommodation_selector_enabled' => 1, 'accommodation_periods_json' => $periods,
            'tickets' => [$this->ticketRow($pass), $this->ticketRow($camp, ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 2])]]))
            ->assertSessionHasErrors('accommodation_selector_enabled');
        $this->assertFalse((bool) $event->fresh()->accommodation_selector_enabled);

        // Complete: accepted.
        $period = AccommodationPeriod::where('event_id', $event->id)->first();
        $periods = $this->periodsJson([['id' => $period?->id, 'key' => 'n1', 'name' => 'Night 1', 'check_in_date' => '2030-07-01', 'check_in_time' => '14:00', 'check_out_date' => '2030-07-02', 'check_out_time' => '12:00']]);
        $admin->put(route('admin.events.update', $event), $this->form($event, ['event_type' => 'accommodation', 'accommodation_selector_enabled' => 1, 'accommodation_periods_json' => $periods,
            'tickets' => [$this->ticketRow($pass), $this->ticketRow($camp, ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 2, 'accommodation_inventory' => 5, 'legacy_commitments' => 'excluded',
                'accommodation_rates' => json_encode([['period_key' => 'n1', 'price' => '1500', 'enabled' => true]])])]]))
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $event->fresh()->accommodation_selector_enabled);
    }

    public function test_an_enabled_rate_needs_a_price_and_max_guests_cannot_be_below_min(): void
    {
        $this->buildAccommodationEvent();
        $admin = $this->actingAs($this->admin());
        $periods = $this->periodsJson(collect([$this->night1, $this->night2, $this->fullStay])->map(fn ($p) => ['id' => $p->id, 'key' => 'p'.$p->id, 'name' => $p->name, 'check_in_date' => $p->check_in_at->toDateString(), 'check_in_time' => $p->check_in_at->format('H:i'), 'check_out_date' => $p->check_out_at->toDateString(), 'check_out_time' => $p->check_out_at->format('H:i'), 'is_active' => true])->all());
        $hutRow = fn (array $x) => $this->ticketRow($this->hut, $x + ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 3, 'accommodation_inventory' => 10]);

        $admin->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'accommodation', 'accommodation_selector_enabled' => 1, 'accommodation_periods_json' => $periods,
            'tickets' => [$this->ticketRow($this->dayPass), $hutRow(['accommodation_rates' => json_encode([['period_key' => 'p'.$this->night1->id, 'price' => '', 'enabled' => true]])])]]))
            ->assertSessionHasErrors('tickets.1.accommodation_rates');
        $admin->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'accommodation', 'accommodation_selector_enabled' => 1, 'accommodation_periods_json' => $periods,
            'tickets' => [$this->ticketRow($this->dayPass), $hutRow(['maximum_guests' => 1])]]))
            ->assertSessionHasErrors('tickets.1.maximum_guests');
        $this->assertSame(2000.0, (float) AccommodationRate::where('event_ticket_id', $this->hut->id)->where('accommodation_period_id', $this->night1->id)->value('price'));
        $this->assertSame(3, $this->hut->fresh()->maximum_guests);
    }

    public function test_switching_back_to_standard_is_refused_while_stay_bookings_exist_and_keeps_config_otherwise(): void
    {
        $this->buildAccommodationEvent();
        $admin = $this->actingAs($this->admin());
        $rows = [$this->ticketRow($this->dayPass), $this->ticketRow($this->hut, ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 3, 'accommodation_inventory' => 10])];

        // No bookings: allowed, and the stays and rates stay stored (hidden) instead of being deleted.
        $admin->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'standard', 'tickets' => $rows]))->assertSessionHasNoErrors();
        $this->assertSame(Event::TYPE_STANDARD, $this->accEvent->fresh()->event_type);
        $this->assertSame(3, AccommodationPeriod::where('event_id', $this->accEvent->id)->count());
        $this->assertSame(3, AccommodationRate::where('event_ticket_id', $this->hut->id)->count());

        // Back to accommodation, then a live booking: switching to standard is refused.
        $admin->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'accommodation', 'tickets' => $rows]))->assertSessionHasNoErrors();
        $this->bookStay($this->hut, $this->night1, 1);
        $admin->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'standard', 'tickets' => $rows]))->assertSessionHasErrors('event_type');
        $this->assertSame(Event::TYPE_ACCOMMODATION, $this->accEvent->fresh()->event_type);
    }

    public function test_a_period_with_bookings_is_deactivated_instead_of_deleted(): void
    {
        $this->buildAccommodationEvent();
        $this->bookStay($this->hut, $this->night2, 1);
        $keep = collect([$this->night1, $this->fullStay])->map(fn ($p) => ['id' => $p->id, 'key' => 'p'.$p->id, 'name' => $p->name, 'check_in_date' => $p->check_in_at->toDateString(), 'check_in_time' => $p->check_in_at->format('H:i'), 'check_out_date' => $p->check_out_at->toDateString(), 'check_out_time' => $p->check_out_at->format('H:i'), 'is_active' => true])->all();

        $this->actingAs($this->admin())->put(route('admin.events.update', $this->accEvent), $this->form($this->accEvent, ['event_type' => 'accommodation', 'accommodation_selector_enabled' => 1,
            'accommodation_periods_json' => $this->periodsJson($keep, [$this->night2->id]),
            'tickets' => [$this->ticketRow($this->dayPass), $this->ticketRow($this->hut, ['ticket_category' => 'accommodation', 'minimum_guests' => 2, 'maximum_guests' => 3, 'accommodation_inventory' => 10])]]))
            ->assertSessionHasNoErrors();

        $night2 = AccommodationPeriod::find($this->night2->id);
        $this->assertNotNull($night2, 'a booked stay is never deleted');
        $this->assertFalse($night2->is_active);
    }

    public function test_the_editor_renders_type_cards_and_accommodation_settings(): void
    {
        $this->buildAccommodationEvent();
        $this->actingAs($this->admin())->get(route('admin.events.edit', $this->accEvent))->assertOk()
            ->assertSee('Standard Event')->assertSee('Accommodation settings')->assertSee('data-acc-periods-json', false)->assertSee('Ticket category');
    }
}
