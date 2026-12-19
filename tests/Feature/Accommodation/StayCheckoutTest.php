<?php

namespace Tests\Feature\Accommodation;

use App\Mail\OrderTicketsIssuedMail;
use App\Mail\StayVoucherMail;
use App\Models\Event;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\StayReservation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsOrders;
use Tests\Support\PinnedSessionManager;
use Tests\Support\PinnedSessionStore;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/** Customer path: listing page → checkout → fake gateway → confirmed stays + one voucher, no admission tickets. */
class StayCheckoutTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private array $l;
    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.fake.enabled' => true, 'checkout.experience' => 'one-page']);
        Mail::fake();
        Http::preventStrayRequests();
        $this->app->singleton('session', fn ($app) => new PinnedSessionManager($app));
        $this->app->forgetInstance('session.store');
        PinnedSessionStore::$pin = substr(hash('sha256', 'stay-browser'), 0, 40);
        $this->app['session.store']->flush();

        $this->makeMethod('fake', 'fake_card');
        $this->l = StayFixtures::listing(['_huts' => 2, '_tents' => 1]);
        $this->buyer = User::factory()->create(['email' => 'stay-buyer@example.test', 'name' => 'Stay Buyer', 'phone' => '+201000000077']);
    }

    private function stay(int $period, array $units): string
    {
        return rtrim(strtr(base64_encode(json_encode(['period' => $period, 'units' => $units])), '+/', '-_'), '=');
    }

    private function book(int $period, array $units, ?Event $event = null)
    {
        return $this->actingAs($this->buyer)->get(route('front.checkout', ['event' => ($event ?? $this->l['event'])->id, 'stay' => $this->stay($period, $units)]));
    }

    private function place(array $o = [])
    {
        return $this->actingAs($this->buyer)->postJson(route('front.checkout.store'), array_merge([
            'full_name' => 'Stay Buyer', 'email' => 'stay-buyer@example.test', 'phone' => '+201000000077', 'payment_method' => 'fake_card',
        ], $o));
    }

    private function pay(Order $order, string $outcome = 'paid')
    {
        $attempt = PaymentAttempt::where('order_id', $order->id)->latest('id')->firstOrFail();

        return $this->actingAs($this->buyer)->post(route('front.payments.fake.complete', $attempt), ['outcome' => $outcome]);
    }

    public function test_the_listing_page_shows_periods_units_and_prices(): void
    {
        $this->get('/events/'.$this->l['event']->slug)->assertOk()
            ->assertSee('Choose your stay')->assertSee('Night 1')->assertSee('Full stay')->assertSee('Hut')->assertSee('Tent')
            ->assertSee('tktStayData', false);
    }

    public function test_a_customer_books_a_full_stay_and_gets_confirmed_reservations_without_admission_tickets(): void
    {
        $this->book($this->l['full']->id, [$this->l['hut']->id => 1, $this->l['tent']->id => 1])->assertRedirect(route('front.checkout'));
        $this->actingAs($this->buyer)->get(route('front.checkout'))->assertOk()->assertSee('Full stay')->assertDontSee('Who is attending?');

        $redirect = $this->place()->assertOk()->json('redirect');
        $order = Order::latest('id')->firstOrFail();
        $this->assertEquals(6000, (float) $order->total_amount);
        $this->assertSame(2, StayReservation::where('order_id', $order->id)->where('status', StayReservation::HELD)->count());

        $this->actingAs($this->buyer)->get($redirect);
        $this->pay($order)->assertRedirect(route('front.checkout.confirmation', $order->order_number));

        $this->assertSame('paid', $order->fresh()->status);
        $rows = StayReservation::where('order_id', $order->id)->get();
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($r) => $r->status === StayReservation::CONFIRMED && $r->stay_unit_id && str_starts_with($r->voucher_token, 'stay_')));
        $this->assertSame(0, IssuedTicket::where('order_id', $order->id)->count());
        $this->assertSame(0, Ticket::where('order_id', $order->id)->count());
        Mail::assertSent(StayVoucherMail::class, 1);
        Mail::assertNotSent(OrderTicketsIssuedMail::class);

        $this->actingAs($this->buyer)->get(route('front.checkout.confirmation', $order->order_number))->assertOk()
            ->assertSee($rows->first()->booking_reference)->assertDontSee('View my tickets');

        // A duplicate gateway callback changes nothing and sends nothing more.
        app(\App\Services\TicketIssuanceService::class)->issueIfPaid($order->fresh());
        $this->assertSame($rows->pluck('booking_reference')->sort()->values()->all(), StayReservation::where('order_id', $order->id)->pluck('booking_reference')->sort()->values()->all());
        Mail::assertSent(StayVoucherMail::class, 1);
    }

    public function test_fully_booked_and_forged_selections_are_refused_server_side(): void
    {
        $other = StayFixtures::listing();
        // Another listing's period id with this listing.
        $this->book($other['n1']->id, [$this->l['hut']->id => 1])->assertRedirect(route('front.events.show', $this->l['event']))->assertSessionHas('error');
        // More units than exist.
        $this->book($this->l['n1']->id, [$this->l['tent']->id => 2])->assertSessionHas('error');

        // Sell the last tent for Night 1, then the full stay is fully booked too.
        $this->book($this->l['n1']->id, [$this->l['tent']->id => 1]);
        $this->place()->assertOk();
        $this->book($this->l['full']->id, [$this->l['tent']->id => 1])->assertSessionHas('error');
        $this->get('/events/'.$this->l['event']->slug.'?period='.$this->l['n1']->id)->assertOk()->assertSee('Fully booked');
    }

    public function test_a_price_change_during_checkout_is_detected(): void
    {
        $this->book($this->l['n1']->id, [$this->l['hut']->id => 1]);
        \App\Models\StayRate::where('stay_unit_type_id', $this->l['hut']->id)->where('stay_period_id', $this->l['n1']->id)->update(['amount' => 2400]);

        $this->place(['expected_total' => 2000])->assertStatus(409)->assertJson(['price_changed' => true]);
        $this->assertSame(0, StayReservation::count());
    }

    public function test_a_failed_payment_releases_the_units(): void
    {
        $this->book($this->l['n1']->id, [$this->l['tent']->id => 1]);
        $this->place()->assertOk();
        $order = Order::latest('id')->firstOrFail();
        $order->forceFill(['status' => 'cancelled'])->save();

        $this->assertSame(StayReservation::RELEASED, StayReservation::where('order_id', $order->id)->value('status'));
        $this->assertSame(1, app(\App\Services\Accommodation\StayInventory::class)->availability($this->l['event'], $this->l['n1'])[$this->l['tent']->id]);
    }

    public function test_public_event_lists_exclude_accommodation_listings(): void
    {
        $standard = $this->makeEvent(['name' => 'Standard Night Party']);
        $this->makeTicket($standard);

        $html = $this->get(route('front.events'))->assertOk()->getContent();
        $this->assertStringContainsString('Standard Night Party', $html);
        $this->assertStringNotContainsString('/events/'.$this->l['event']->slug.'"', $html);
    }
}
