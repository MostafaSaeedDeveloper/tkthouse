<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Accommodation\AccommodationStorefront;
use App\Support\OrderPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsAccommodation;
use Tests\TestCase;

/** Public event page panel, the Orders screen (type badge, filter, details, export) and the stay line on customer documents. */
class AccommodationStorefrontOrdersTest extends TestCase
{
    use BuildsAccommodation;
    use RefreshDatabase;

    private function staff(): User
    {
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        foreach (['orders.view', 'showing_orders'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create(), fn ($u) => $u->givePermissionTo(['orders.view', 'showing_orders']));
    }

    private function admissionOrder(string $number): Order
    {
        $customer = Customer::create(['first_name' => 'Day', 'last_name' => 'Buyer', 'email' => 'day'.$number.'@example.test']);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => $number, 'status' => 'paid', 'payment_method' => 'fake_card', 'subtotal_amount' => 500, 'total_amount' => 500, 'paid_at' => now()]);
        OrderItem::create(['order_id' => $order->id, 'event_id' => $this->accEvent->id, 'event_ticket_id' => $this->dayPass->id, 'ticket_name' => 'Island Fest - Day Pass', 'ticket_price' => 500, 'quantity' => 1, 'line_total' => 500, 'holder_name' => 'Day Buyer', 'holder_email' => 'day@example.test']);

        return $order;
    }

    public function test_the_event_page_offers_both_panels_and_keeps_accommodation_out_of_the_regular_list(): void
    {
        $this->buildAccommodationEvent();
        $page = $this->get(route('front.events.show', $this->accEvent))->assertOk();

        $page->assertSee('data-acc-seg', false)->assertSee('Event Tickets')->assertSee('Choose your stay')->assertSee('Night 1')->assertSee('Full Stay');
        $page->assertSee('data-id="ticket-'.$this->dayPass->id.'"', false);
        $page->assertDontSee('data-id="ticket-'.$this->hut->id.'"', false);
        $page->assertSee('data-acc-ticket="'.$this->hut->id.'"', false);
    }

    public function test_an_accommodation_only_event_shows_the_stay_panel_without_tabs(): void
    {
        $this->buildAccommodationEvent();
        $this->dayPass->delete();

        $this->get(route('front.events.show', $this->accEvent))->assertOk()
            ->assertDontSee('data-acc-seg', false)->assertSee('Book your stay')->assertSee('data-acc-ticket="'.$this->hut->id.'"', false)
            ->assertDontSee('Tickets not available yet');
    }

    public function test_with_the_selector_off_the_page_is_the_regular_ticket_list(): void
    {
        $this->buildAccommodationEvent();
        $this->accEvent->forceFill(['accommodation_selector_enabled' => false])->save();

        $this->get(route('front.events.show', $this->accEvent))->assertOk()
            ->assertDontSee('data-acc-seg', false)->assertDontSee('Choose your stay')
            ->assertSee('data-id="ticket-'.$this->hut->id.'"', false);
    }

    public function test_the_panel_data_carries_prices_availability_and_hides_draft_or_disabled_stays(): void
    {
        $this->buildAccommodationEvent([], 3);
        $tent = $this->accommodationTicket('Tent', 2, [1500, null, 2500]);
        $this->bookStay($tent, $this->night1, 2);
        $this->night2->forceFill(['needs_confirmation' => true])->save();

        $data = app(AccommodationStorefront::class)->forEvent($this->accEvent->fresh());
        $this->assertSame(['Night 1', 'Full Stay'], array_column($data['periods'], 'name'));
        $tentData = collect($data['tickets'])->firstWhere('id', $tent->id);
        $this->assertSame(['price' => 1500.0, 'left' => 0], $tentData['offers'][$this->night1->id]);
        $this->assertSame(['price' => 2500.0, 'left' => 0], $tentData['offers'][$this->fullStay->id], 'Full Stay overlaps the booked Night 1');
        $this->assertArrayNotHasKey($this->night2->id, $tentData['offers']);
        $this->assertSame(1500.0, $tentData['from']);
        $this->assertSame(3, collect($data['tickets'])->firstWhere('id', $this->hut->id)['offers'][$this->night1->id]['left']);
        $this->assertNull(app(AccommodationStorefront::class)->forEvent(Event::create(['name' => 'Plain', 'event_date' => '2030-01-01', 'event_time' => '20:00:00', 'location' => 'X', 'description' => '', 'status' => 'active'])));
    }

    public function test_orders_get_a_type_from_their_actual_items_including_older_unstamped_items(): void
    {
        $this->buildAccommodationEvent();
        $admission = $this->admissionOrder('2000000001');
        $stay = $this->bookStay($this->hut, $this->night1, 2);
        $mixed = $this->bookStay($this->hut, $this->fullStay, 1);
        OrderItem::create(['order_id' => $mixed->id, 'event_id' => $this->accEvent->id, 'event_ticket_id' => $this->dayPass->id, 'ticket_name' => 'Island Fest - Day Pass', 'ticket_price' => 500, 'quantity' => 1, 'line_total' => 500, 'holder_name' => 'Day', 'holder_email' => 'day@example.test']);
        $legacy = $this->admissionOrder('2000000002');
        $legacy->items()->first()->update(['event_ticket_id' => $this->hut->id, 'ticket_category' => null]); // sold before categories existed

        $type = fn (Order $o) => OrderPresenter::type($o->fresh()->load('items.eventTicket'));
        $this->assertSame(['admission', 'accommodation', 'mixed', 'accommodation'], [$type($admission), $type($stay), $type($mixed), $type($legacy)]);

        $this->actingAs($this->staff());
        $list = fn (string $t) => $this->get(route('admin.orders.index', ['order_type' => $t, 'event_id' => 'all']))->assertOk();
        $list('mixed')->assertSee($mixed->order_number)->assertDontSee($stay->order_number)->assertDontSee($admission->order_number);
        $list('accommodation')->assertSee($stay->order_number)->assertSee($legacy->order_number)->assertDontSee($mixed->order_number)->assertDontSee($admission->order_number);
        $list('admission')->assertSee($admission->order_number)->assertDontSee($stay->order_number)->assertDontSee($legacy->order_number);
        $this->get(route('admin.orders.index', ['event_id' => 'all']))->assertOk()->assertSee('a-ord-kind--mixed', false)->assertSee('a-ord-kind--admission', false);
    }

    public function test_order_details_show_the_stay_and_the_export_has_type_columns(): void
    {
        $this->buildAccommodationEvent();
        $stay = $this->bookStay($this->hut, $this->fullStay, 1);
        $staff = $this->staff();
        $staff->forceFill(['username' => 'superadmin'])->save(); // the export is a super-admin action
        $this->actingAs($staff);

        $this->get(route('admin.orders.show', $stay))->assertOk()->assertSee('Booking holder')->assertSee('Full Stay')->assertSee('Capacity is not attendance');

        $csv = $this->get(route('admin.orders.export', ['event_id' => 'all']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Order Type', $csv);
        $this->assertStringContainsString('Accommodation', $csv);
        $this->assertStringContainsString('Full Stay', $csv);
    }

    public function test_customer_documents_show_the_stay_only_for_items_sold_with_one(): void
    {
        $this->buildAccommodationEvent();
        $stay = $this->bookStay($this->hut, $this->night1, 1);
        $admission = $this->admissionOrder('2000000003');

        $render = fn (Order $o) => (new \App\Mail\OrderTicketsIssuedMail($o->fresh()))->render();
        $this->assertStringContainsString('<strong>Accommodation</strong> · Night 1', $render($stay));
        $this->assertStringNotContainsString('<strong>Accommodation</strong>', $render($admission));
    }
}
