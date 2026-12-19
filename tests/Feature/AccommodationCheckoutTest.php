<?php

namespace Tests\Feature;

use App\Models\EventFee;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PromoCode;
use App\Models\User;
use App\Services\Accommodation\AccommodationInventory;
use App\Services\Checkout\CheckoutSelection;
use App\Services\Checkout\OrderPlacementService;
use App\Services\Payments\GatewayResult;
use App\Services\Payments\PaymentService;
use App\Services\PendingPaymentExpiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsAccommodation;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

class AccommodationCheckoutTest extends TestCase
{
    use BuildsAccommodation, BuildsOrders, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        config(['checkout.experience' => 'one-page']);
        $this->user = User::factory()->create(['name' => 'Sara Test', 'email' => 'sara@example.com', 'email_verified_at' => now()]);
        $this->buildAccommodationEvent();
    }

    private function begin(array $rows)
    {
        return $this->actingAs($this->user)->get(route('front.checkout', ['event' => $this->accEvent->id, 'cart' => $this->encodeCart($rows)]));
    }

    private function holder(): array
    {
        return ['name' => 'Sara Test', 'phone' => '01000000000', 'email' => 'sara@example.com'];
    }

    private function attendee(): array
    {
        return $this->holder() + ['gender' => 'female', 'social_profile' => 'https://instagram.com/sara'];
    }

    private function submit(array $attendees)
    {
        return $this->actingAs($this->user)->post(route('front.checkout.store'), ['full_name' => 'Sara Test', 'email' => 'sara@example.com', 'phone' => '01000000000', 'attendees' => $attendees]);
    }

    /** Places an order directly (same service the checkout uses). */
    private function place(array $rows, ?string $promo = null, ?string $method = null): Order
    {
        $selection = app(CheckoutSelection::class)->build($this->accEvent->fresh(), collect($rows));
        $units = collect($selection['units']);
        $attendees = $units->map(fn ($u) => ($u['category'] === 'accommodation' ? $this->holder() + ['gender' => '', 'social_profile' => ''] : $this->attendee()))->all();

        return app(OrderPlacementService::class)->place($this->user, $this->accEvent->fresh(), $units, ['first_name' => 'Sara', 'last_name' => 'Test', 'email' => 'sara@example.com', 'phone' => '0100'], $attendees, $promo, $method);
    }

    public function test_admission_only_checkout_is_unchanged(): void
    {
        $this->begin([['ticket_id' => $this->dayPass->id, 'qty' => 2]])->assertRedirect(route('front.checkout'));
        $this->actingAs($this->user)->get(route('front.checkout'))->assertOk()->assertSee('Who is attending?')->assertDontSee('Booking holder');
        $this->submit([$this->attendee(), $this->attendee()])->assertRedirect();

        $order = Order::firstOrFail();
        $this->assertEqualsWithDelta(1000.0, (float) $order->total_amount, 0.001);
        $this->assertSame(['admission', 'admission'], $order->items->pluck('ticket_category')->all());
        $this->assertNull($order->items->first()->accommodation_period_id);
    }

    public function test_admission_still_requires_gender_and_social_link(): void
    {
        $this->begin([['ticket_id' => $this->dayPass->id, 'qty' => 1]]);
        $this->submit([$this->holder()])->assertSessionHasErrors(['attendees.0.gender', 'attendees.0.social_profile']);
        $this->assertSame(0, Order::count());
    }

    public function test_accommodation_only_checkout_uses_the_stay_price_and_a_booking_holder(): void
    {
        $this->begin([['ticket_id' => $this->hut->id, 'qty' => 2, 'period_id' => $this->fullStay->id, 'price' => 1]])->assertRedirect(route('front.checkout'));
        $this->actingAs($this->user)->get(route('front.checkout'))->assertOk()
            ->assertSee('Booking holder')->assertSee('Full Stay')->assertSee('Check-in')->assertSee('per stay')->assertDontSee('att_0_social');

        $this->submit([$this->holder(), $this->holder()])->assertRedirect();

        $order = Order::with('items')->firstOrFail();
        $this->assertEqualsWithDelta(7000.0, (float) $order->subtotal_amount, 0.001); // 2 × 3,500 — never the client price, never × guests
        $this->assertCount(2, $order->items);
        $item = $order->items->first();
        $this->assertSame('accommodation', $item->ticket_category);
        $this->assertSame($this->fullStay->id, $item->accommodation_period_id);
        $this->assertSame('2030-12-31 14:00:00', $item->accommodation_check_in_at->format('Y-m-d H:i:s'));
        $this->assertSame('2031-01-02 12:00:00', $item->accommodation_check_out_at->format('Y-m-d H:i:s'));
        $snap = $item->accommodation_snapshot;
        $this->assertSame('Hut', $snap['accommodation_name']);
        $this->assertSame('Full Stay', $snap['period_name']);
        $this->assertSame(2, $snap['nights']);
        $this->assertSame(2, $snap['minimum_guests']);
        $this->assertSame(3, $snap['maximum_guests']);
        $this->assertSame('EGP', $snap['currency']);
        $this->assertEqualsWithDelta(3500.0, $snap['price'], 0.001);
        $this->assertNull($item->holder_gender);
    }

    public function test_mixed_checkout_applies_existing_fees_and_promo_once(): void
    {
        EventFee::create(['event_id' => $this->accEvent->id, 'name' => 'Service', 'fee_type' => 'percentage', 'value' => 10]);
        PromoCode::create(['code' => 'STAY10', 'discount_type' => 'fixed', 'discount_value' => 100, 'is_active' => true]);

        $order = $this->place([
            ['ticket_id' => $this->dayPass->id, 'qty' => 1],
            ['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night1->id],
        ], 'STAY10');

        // subtotal 500 + 2,000 = 2,500; fee 10% of subtotal = 250; promo −100
        $this->assertEqualsWithDelta(2500.0, (float) $order->subtotal_amount, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $order->discount_amount, 0.001);
        $this->assertEqualsWithDelta(2650.0, (float) $order->total_amount, 0.001);
        $this->assertEqualsCanonicalizing(['admission', 'accommodation'], $order->items->pluck('ticket_category')->all());
    }

    public function test_switching_stays_changes_the_price_and_combines_with_other_stays(): void
    {
        $night = $this->place([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night1->id]]);
        $full = $this->place([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->fullStay->id]]);
        $this->assertEqualsWithDelta(2000.0, (float) $night->total_amount, 0.001);
        $this->assertEqualsWithDelta(3500.0, (float) $full->total_amount, 0.001);

        $both = $this->place([['ticket_id' => $this->hut->id, 'qty' => 2, 'period_id' => $this->night1->id], ['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night2->id]]);
        $this->assertCount(3, $both->items);
        $this->assertSame([$this->night1->id, $this->night1->id, $this->night2->id], $both->items->pluck('accommodation_period_id')->all());
    }

    public function test_invalid_stay_combinations_are_refused(): void
    {
        $cases = [
            'no stay chosen' => [['ticket_id' => $this->hut->id, 'qty' => 1]],
            'stay of another event' => [['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => 99999]],
            'stay on an admission ticket' => [['ticket_id' => $this->dayPass->id, 'qty' => 1, 'period_id' => $this->night1->id]],
        ];
        $this->night2->update(['is_active' => false]);
        $cases['disabled stay'] = [['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night2->id]];
        $tent = $this->accommodationTicket('Tent', 5, [1500, null, null]);
        $cases['rate not enabled'] = [['ticket_id' => $tent->id, 'qty' => 1, 'period_id' => $this->fullStay->id]];
        $incomplete = $this->accommodationTicket('Big Tent', 5, [1500, 1500, 2500], ['accommodation_inventory' => null]);
        $cases['incomplete ticket'] = [['ticket_id' => $incomplete->id, 'qty' => 1, 'period_id' => $this->night1->id]];
        $cases['over the per-order limit across stays'] = [['ticket_id' => $this->hut->id, 'qty' => 6, 'period_id' => $this->night1->id], ['ticket_id' => $this->hut->id, 'qty' => 5, 'period_id' => $this->night2->id]];

        foreach ($cases as $label => $rows) {
            try {
                app(CheckoutSelection::class)->build($this->accEvent->fresh(), collect($rows));
                $this->fail("accepted: $label");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // the HTTP entry point refuses too and creates nothing
        $this->begin([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => 99999]])->assertRedirect(route('front.events.show', $this->accEvent));
        $this->assertSame(0, Order::count());
    }

    public function test_fully_booked_stays_are_refused_and_never_partially_filled(): void
    {
        $this->bookStay($this->hut, $this->night1, 9);
        try {
            $this->place([['ticket_id' => $this->hut->id, 'qty' => 2, 'period_id' => $this->fullStay->id]]);
            $this->fail('oversold');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Only 1', collect($e->errors())->flatten()->first());
        }
        $this->assertSame(1, Order::count()); // only the fixture order
        $this->place([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->fullStay->id]]);
        $this->expectException(ValidationException::class);
        $this->place([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night1->id]]);
    }

    public function test_the_last_unit_can_be_sold_only_once(): void
    {
        $this->bookStay($this->hut, $this->night2, 9);
        // Two shoppers both saw "1 left" (their selections were valid when built)...
        $a = collect(app(CheckoutSelection::class)->build($this->accEvent->fresh(), collect([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->fullStay->id]]))['units']);
        $b = collect(app(CheckoutSelection::class)->build($this->accEvent->fresh(), collect([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night2->id]]))['units']);
        $buyer = ['first_name' => 'Sara', 'last_name' => 'Test', 'email' => 'sara@example.com'];
        $att = [$this->holder() + ['gender' => '', 'social_profile' => '']];

        app(OrderPlacementService::class)->place($this->user, $this->accEvent->fresh(), $a, $buyer, $att, null, null);
        // ...the second placement re-checks under the ticket lock and is refused.
        $this->expectException(ValidationException::class);
        app(OrderPlacementService::class)->place($this->user, $this->accEvent->fresh(), $b, $buyer, $att, null, null);
    }

    public function test_snapshots_survive_renames_and_stay_edits(): void
    {
        $order = $this->place([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night1->id]]);
        $this->hut->update(['name' => 'Renamed Hut']);
        $this->night1->update(['name' => 'Changed', 'check_in_at' => '2030-12-31 18:00:00']);
        \App\Models\AccommodationRate::query()->update(['price' => 9999]);

        $item = $order->items()->first();
        $this->assertSame('Hut', $item->accommodation_snapshot['accommodation_name']);
        $this->assertSame('Night 1', $item->accommodation_snapshot['period_name']);
        $this->assertSame('2030-12-31 14:00:00', $item->accommodation_check_in_at->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta(2000.0, (float) $item->ticket_price, 0.001);
    }

    public function test_one_unit_issues_one_ticket_whatever_the_guest_capacity(): void
    {
        $order = $this->place([['ticket_id' => $this->hut->id, 'qty' => 3, 'period_id' => $this->night1->id]]);
        $order->update(['status' => 'paid', 'paid_at' => now()]);
        app(\App\Services\TicketIssuanceService::class)->issueIfPaid($order->fresh());

        $this->assertSame(3, IssuedTicket::where('order_id', $order->id)->count());
        $this->assertSame(3, \App\Models\Ticket::where('order_id', $order->id)->count());
        $this->assertSame(['not_checked_in'], \App\Models\Ticket::where('order_id', $order->id)->pluck('status')->unique()->values()->all());
    }

    public function test_while_the_selector_is_off_accommodation_tickets_sell_as_before_and_stays_are_refused(): void
    {
        $this->accEvent->forceFill(['accommodation_selector_enabled' => false])->save();

        $order = $this->place([['ticket_id' => $this->hut->id, 'qty' => 1]]);
        $this->assertEqualsWithDelta(2000.0, (float) $order->total_amount, 0.001); // the ticket's own price, as today
        $this->assertSame('accommodation', $order->items->first()->ticket_category);
        $this->assertNull($order->items->first()->accommodation_period_id);

        $this->expectException(ValidationException::class);
        app(CheckoutSelection::class)->build($this->accEvent->fresh(), collect([['ticket_id' => $this->hut->id, 'qty' => 1, 'period_id' => $this->night1->id]]));
    }

    /* ---------------------------------------------------------------- payment lifecycle */

    private function directOrder(int $qty, $period): array
    {
        $this->accEvent->update(['requires_booking_approval' => false]);
        $this->makeMethod('paymob', 'paymob_card', ['api_key' => 'k', 'iframe_id' => '1', 'integration_id' => '2']);
        $order = $this->place([['ticket_id' => $this->hut->id, 'qty' => $qty, 'period_id' => $period->id]], null, 'paymob_card');
        $attempt = PaymentAttempt::create(['order_id' => $order->id, 'provider' => 'paymob', 'method_code' => 'paymob_card', 'reference' => $order->order_number.'-r1', 'amount' => $order->total_amount, 'currency' => 'EGP', 'status' => 'initiated']);

        return [$order, $attempt];
    }

    private function pay(Order $order, PaymentAttempt $attempt, string $tx = 'tx-1'): string
    {
        return app(PaymentService::class)->settle($attempt->fresh(), new GatewayResult(GatewayResult::PAID, $tx, (float) $order->total_amount, 'EGP', $attempt->reference));
    }

    private function expire(Order $order): void
    {
        $order->update(['payment_timeout_started_at' => now()->subHours(5), 'payment_timeout_minutes' => 60]);
        app(PendingPaymentExpiryService::class)->expireDueOrders();
        $this->assertSame('canceled', $order->fresh()->status);
    }

    public function test_an_expired_hold_releases_the_units(): void
    {
        [$order] = $this->directOrder(4, $this->night1);
        $inv = app(AccommodationInventory::class);
        $this->assertSame(6, $inv->available($this->hut->fresh(), $this->night1));
        $order->update(['payment_timeout_started_at' => now()->subHours(5), 'payment_timeout_minutes' => 60]);
        $this->assertSame(10, $inv->available($this->hut->fresh(), $this->night1)); // released as soon as the deadline passes
    }

    public function test_a_late_payment_is_honoured_when_the_stay_is_still_free(): void
    {
        [$order, $attempt] = $this->directOrder(2, $this->fullStay);
        $this->expire($order);

        $this->assertSame(PaymentService::OUTCOME_PAID, $this->pay($order, $attempt));
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(8, app(AccommodationInventory::class)->available($this->hut->fresh(), $this->night1));
    }

    public function test_a_late_payment_that_cannot_be_fully_fulfilled_is_kept_and_flagged_not_refunded(): void
    {
        [$order, $attempt] = $this->directOrder(2, $this->fullStay);
        $this->expire($order);
        $this->bookStay($this->hut, $this->night2, 9); // only 1 left for the full stay now

        $this->assertSame(PaymentService::OUTCOME_REVIEW_REQUIRED, $this->pay($order, $attempt));
        $this->assertSame('canceled', $order->fresh()->status);
        $this->assertSame('paid', $attempt->fresh()->status);                 // the money is recorded
        $this->assertSame('accommodation_unavailable', $attempt->fresh()->meta['needs_review']);
        $this->assertSame('Accommodation unavailable', $attempt->fresh()->reviewReason()[0]);
        $this->assertSame(0, IssuedTicket::count());
        $this->assertSame(0, \App\Models\PaymentRefund::count());             // never refunded automatically
        $this->assertSame(1, app(AccommodationInventory::class)->available($this->hut->fresh(), $this->fullStay)); // and it holds nothing
    }

    public function test_duplicate_payment_notifications_count_the_booking_once(): void
    {
        [$order, $attempt] = $this->directOrder(3, $this->night1);
        $this->assertSame(PaymentService::OUTCOME_PAID, $this->pay($order, $attempt));
        $this->assertSame(PaymentService::OUTCOME_ALREADY_PAID, $this->pay($order, $attempt));
        $this->assertSame(PaymentService::OUTCOME_ALREADY_PAID, $this->pay($order, $attempt));

        $this->assertSame(7, app(AccommodationInventory::class)->available($this->hut->fresh(), $this->night1));
        $this->assertSame(3, IssuedTicket::where('order_id', $order->id)->count());
    }

    public function test_a_pending_order_inside_its_deadline_is_paid_normally(): void
    {
        [$order, $attempt] = $this->directOrder(10, $this->night1); // takes every unit
        $this->assertSame(0, app(AccommodationInventory::class)->available($this->hut->fresh(), $this->night1));
        $this->assertSame(PaymentService::OUTCOME_PAID, $this->pay($order, $attempt));
        $this->assertSame('paid', $order->fresh()->status);
    }
}
