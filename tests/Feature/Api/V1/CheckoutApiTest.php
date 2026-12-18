<?php

namespace Tests\Feature\Api\V1;

use App\Mail\LoginOtpMail;
use App\Models\CheckoutRouting;
use App\Models\Event;
use App\Models\EventFee;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\MobileCheckoutRequest;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * Mobile booking & checkout (Phase 2). Test database, synthetic data, the FAKE gateway only (Http::preventStrayRequests),
 * mail and notifications faked: no real customer, order, payment or message is ever involved.
 */
class CheckoutApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    private Event $event;
    private EventTicket $ga;
    private EventTicket $vip;
    private EventTicket $couple;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.checkout.enabled' => true, 'payments.fake.enabled' => true]);
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();

        $this->makeMethod('fake', 'fake_card');
        $this->event = $this->makeEvent(['name' => 'Mobile Night']);
        $this->ga = $this->makeTicket($this->event, ['name' => 'GA', 'price' => 200, 'max_per_order' => 4]);
        $this->vip = $this->makeTicket($this->event, ['name' => 'VIP', 'price' => 500, 'max_per_order' => 2, 'gender' => 'female']);
        $this->couple = $this->makeTicket($this->event, ['name' => 'Couple', 'price' => 700, 'is_couple' => true]);
    }

    /* ================================================================ helpers */

    private function items(array $qty): array
    {
        return collect($qty)->map(fn ($q, $id) => ['ticket_type_id' => $id, 'quantity' => $q])->values()->all();
    }

    private function holder(int $i, array $o = []): array
    {
        $names = [1 => 'Holder One', 'Holder Two', 'Holder Three', 'Holder Four', 'Holder Five', 'Holder Six'];

        return array_merge(['name' => $names[$i], 'email' => "holder{$i}@mail.test", 'phone' => '+20 100 000 00'.$i, 'gender' => 'male', 'social_profile' => '@holder'.$i], $o);
    }

    private function orderBody(array $qty, array $o = []): array
    {
        $people = array_sum($qty);

        return array_merge([
            'event' => $this->event->slug,
            'items' => $this->items($qty),
            'buyer' => ['full_name' => 'Buyer Person', 'email' => '', 'phone' => '+201000000000'],
            'attendees' => array_map(fn ($i) => $this->holder($i), range(1, $people)),
            'payment_method' => 'fake_card',
            'expected_total' => $this->quoteTotal($qty, $o['promo_code'] ?? null),
        ], $o);
    }

    private function quoteTotal(array $qty, ?string $promo = null): float
    {
        $this->app['auth']->forgetGuards();

        return (float) $this->withoutHeader('Authorization')->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $this->items($qty), 'promo_code' => $promo])
            ->assertOk()->json('data.total.amount');
    }

    private function place(string $token, array $body, ?string $key = null)
    {
        return $this->bearer($token)->withHeader('Idempotency-Key', $key ?? Str::random(32))->postJson('/api/v1/checkout/orders', $body);
    }

    private function nothingWasCreated(): void
    {
        $this->assertSame(0, Order::count());
        $this->assertSame(0, PaymentAttempt::count());
        $this->assertSame(0, CheckoutRouting::count());
        $this->assertSame(0, MobileCheckoutRequest::count());
    }

    /** Opens the hosted page exactly as the in-app browser does and returns the fake gateway attempt. */
    private function openPayment(User $user, string $token, string $orderNumber): PaymentAttempt
    {
        $url = $this->bearer($token)->postJson("/api/v1/me/orders/{$orderNumber}/payment-session")->assertOk()->json('data.url');
        $this->app['auth']->forgetGuards();

        $gateway = $this->withHeaders(['Authorization' => ''])->get($url)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString("/orders/", $gateway);

        // Following the redirect: the website's own gateway route starts the attempt (PaymentService::start).
        $this->get($gateway)->assertRedirect();

        return PaymentAttempt::query()->whereHas('order', fn ($q) => $q->where('order_number', $orderNumber))->latest('id')->firstOrFail();
    }

    private function completeFake(User $user, PaymentAttempt $attempt, string $outcome): void
    {
        // The simulator page is the website's; its owner (signed in) may complete it.
        $this->actingAs($user, 'web')->post(route('front.payments.fake.complete', $attempt), ['outcome' => $outcome])->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    /* ================================================================ feature flag */

    public function test_every_checkout_endpoint_is_off_until_explicitly_enabled(): void
    {
        config(['mobile.checkout.enabled' => false]);
        [$user, $token] = $this->customerWithToken();
        $order = $this->makePendingOrder($user);

        $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $this->items([$this->ga->id => 1])])
            ->assertStatus(503)->assertJsonPath('code', 'checkout_disabled');
        $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'A B', 'email' => 'a@mail.test'])->assertStatus(503);
        $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)->assertStatus(503);
        $this->place($token, ['event' => $this->event->slug])->assertStatus(503);
        $this->bearer($token)->postJson("/api/v1/me/orders/{$order->order_number}/payment-session")->assertStatus(503);
        $this->bearer($token)->getJson("/api/v1/me/orders/{$order->order_number}/payment-status")->assertStatus(503);
        $this->get('/app/pay/'.$order->order_number.'?nonce=x')->assertStatus(503);

        // Phase 1 endpoints are unaffected.
        $this->bearer($token)->getJson('/api/v1/me/orders')->assertOk();
    }

    /* ================================================================ quote, pricing, promo */

    public function test_quote_uses_server_prices_timed_discounts_fees_and_creates_nothing(): void
    {
        $this->ga->update(['discount_type' => 'percent', 'discount_value' => 25, 'discount_starts_at' => now()->subDay(), 'discount_ends_at' => now()->addHours(3)]);
        EventFee::create(['event_id' => $this->event->id, 'name' => 'Service', 'fee_type' => 'percentage', 'value' => 10]);
        EventFee::create(['event_id' => $this->event->id, 'name' => 'Booking', 'fee_type' => 'fixed', 'value' => 20]);

        $data = $this->postJson('/api/v1/checkout/quote', [
            'event' => $this->event->slug,
            'items' => $this->items([$this->ga->id => 2, $this->vip->id => 1]),
        ])->assertOk()->json('data');

        // GA 200 -25% = 150 ×2 = 300; VIP 500 → subtotal 800; fees 10% of 800 = 80 + 20 fixed; total 900.
        $this->assertSame('800.00', $data['subtotal']['amount']);
        $this->assertSame('150.00', $data['lines'][0]['unit_price']['amount']);
        $this->assertSame(['Service', 'Booking'], array_column($data['fees'], 'name'));
        $this->assertSame('100.00', $data['fees_total']['amount']);
        $this->assertSame('900.00', $data['total']['amount']);
        $this->assertSame('EGP', $data['currency']);
        $this->assertNull($data['discount']);
        $this->assertSame(3, $data['people']);
        $this->assertCount(3, $data['holders']);
        $this->assertSame('female', $data['holders'][2]['fixed_gender']);
        $this->assertNotNull($data['price_valid_until'], 'the quote says when the timed discount ends');

        $this->nothingWasCreated();
    }

    public function test_quote_and_website_pricing_are_the_same_function(): void
    {
        EventFee::create(['event_id' => $this->event->id, 'name' => 'Service', 'fee_type' => 'percentage', 'value' => 7.5]);
        PromoCode::create(['code' => 'TEN', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true]);

        $api = $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $this->items([$this->ga->id => 3]), 'promo_code' => 'ten'])->json('data');

        $units = collect(app(\App\Services\Checkout\CheckoutSelection::class)->build($this->event, collect([['ticket_id' => $this->ga->id, 'qty' => 3]]))['units']);
        $web = app(\App\Services\Checkout\CheckoutPricing::class)->quote($this->event, $units, 'TEN');

        $this->assertSame(number_format($web->total, 2, '.', ''), $api['total']['amount']);
        $this->assertSame(number_format($web->discount, 2, '.', ''), $api['discount']['amount']);
        $this->assertSame(number_format($web->feesTotal, 2, '.', ''), $api['fees_total']['amount']);
        $this->assertSame('TEN', $api['promo']['code']);
    }

    public function test_quote_enforces_quantity_couple_and_availability_rules(): void
    {
        $quote = fn (array $qty) => $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $this->items($qty)]);

        $quote([$this->ga->id => 5])->assertStatus(409)->assertJsonPath('code', 'selection_unavailable')
            ->assertJsonPath('message', 'Maximum allowed quantity for GA is 4.');
        $quote([$this->couple->id => 1])->assertStatus(409)->assertJsonPath('message', 'Couple is couples only and must be booked as 2 tickets.');
        $quote([$this->couple->id => 2])->assertOk()->assertJsonPath('data.total.amount', '1400.00');
        $quote([$this->ga->id => 0])->assertStatus(409)->assertJsonPath('message', 'No tickets selected.');

        // Splitting one type across rows cannot bypass its maximum.
        $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => [
            ['ticket_type_id' => $this->ga->id, 'quantity' => 3], ['ticket_type_id' => $this->ga->id, 'quantity' => 3],
        ]])->assertStatus(409);

        // Sold out (inactive) type, a type of another event, an event closed for booking.
        $this->ga->update(['status' => 'sold_out']);
        $quote([$this->ga->id => 1])->assertStatus(409)->assertJsonPath('message', 'One of the selected tickets is no longer available.');
        $other = $this->makeTicket($this->makeEvent(['name' => 'Other']));
        $quote([$other->id => 1])->assertStatus(409);
        $this->event->update(['status' => Event::ENDED]);
        $quote([$this->vip->id => 1])->assertStatus(409)->assertJsonPath('message', 'Booking is closed for this event.');

        $this->postJson('/api/v1/checkout/quote', ['event' => 'no-such-event', 'items' => $this->items([$this->vip->id => 1])])->assertStatus(409);
        $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => [['ticket_type_id' => 'x', 'quantity' => -1]]])
            ->assertStatus(422)->assertJsonValidationErrors(['items.0.ticket_type_id', 'items.0.quantity']);
        $this->nothingWasCreated();
    }

    public function test_promo_codes_apply_remove_and_report_why_they_cannot_be_used(): void
    {
        PromoCode::create(['code' => 'SAVE50', 'discount_type' => 'fixed', 'discount_value' => 50, 'is_active' => true]);
        PromoCode::create(['code' => 'OFF', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => false]);
        PromoCode::create(['code' => 'OLD', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true, 'ends_at' => now()->subDay()]);
        PromoCode::create(['code' => 'SOON', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true, 'starts_at' => now()->addDay()]);
        PromoCode::create(['code' => 'FULL', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true, 'usage_limit' => 2, 'used_count' => 2]);
        PromoCode::create(['code' => 'HUGE', 'discount_type' => 'fixed', 'discount_value' => 5000, 'is_active' => true]);

        $q = fn (?string $code) => $this->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $this->items([$this->ga->id => 1]), 'promo_code' => $code]);

        $q('save50')->assertOk()->assertJsonPath('data.discount.amount', '50.00')->assertJsonPath('data.total.amount', '150.00')->assertJsonPath('data.promo.code', 'SAVE50');
        $q(null)->assertOk()->assertJsonPath('data.discount', null)->assertJsonPath('data.promo', null)->assertJsonPath('data.total.amount', '200.00');
        $q('HUGE')->assertOk()->assertJsonPath('data.discount.amount', '200.00')->assertJsonPath('data.total.amount', '0.00'); // capped at the subtotal

        foreach (['NOPE' => 'Promo code is invalid.', 'OFF' => 'Promo code is invalid.', 'OLD' => 'Promo code has expired.', 'SOON' => 'Promo code is not active yet.', 'FULL' => 'Promo code usage limit reached.'] as $code => $message) {
            $q($code)->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.promo_code.0', $message);
        }

        $this->assertSame(0, (int) PromoCode::where('code', 'SAVE50')->value('used_count'), 'a quote never consumes a promo');
    }

    public function test_quote_accepts_guests_and_customers_but_rejects_a_bad_token(): void
    {
        [, $token] = $this->customerWithToken();
        $body = ['event' => $this->event->slug, 'items' => $this->items([$this->ga->id => 1])];

        $this->postJson('/api/v1/checkout/quote', $body)->assertOk();
        $this->bearer($token)->postJson('/api/v1/checkout/quote', $body)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->bearer('1|not-a-real-token')->postJson('/api/v1/checkout/quote', $body)->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    }

    /* ================================================================ buyer & guest verification */

    public function test_guest_with_a_new_email_gets_a_code_then_a_token_and_can_book_without_a_password(): void
    {
        $res = $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'Nour Adel', 'email' => 'Nour.New@Mail.test', 'phone' => '+201111111111'])
            ->assertOk()->assertJsonPath('data.status', 'verification_required')->assertJsonPath('data.email_masked', fn ($m) => ! str_contains($m, 'nour.new'));

        $user = User::where('email', 'nour.new@mail.test')->firstOrFail();
        $this->assertNotNull($user->passwordless_since);
        $this->assertNull($user->email_verified_at, 'the mailbox is not proven yet');
        $this->assertSame(0, Order::count());

        $code = null;
        Mail::assertSent(LoginOtpMail::class, function (LoginOtpMail $mail) use (&$code) {
            $code = $mail->otpCode;

            return $mail->hasTo('nour.new@mail.test');
        });

        $verified = $this->postJson('/api/v1/auth/otp/verify', [
            'email' => 'nour.new@mail.test', 'challenge_id' => $res->json('data.challenge_id'), 'code' => $code, 'device_name' => 'Test phone',
        ])->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);

        $token = $verified->json('data.token');
        $body = $this->orderBody([$this->ga->id => 1], ['buyer' => ['full_name' => 'Nour Adel', 'email' => 'nour.new@mail.test', 'phone' => '+201111111111']]);
        $order = $this->place($token, $body)->assertCreated()->json('data.order');

        $this->assertSame('pending_payment', $order['status']);
        $this->assertSame($user->id, Order::first()->user_id);
        $this->assertFalse((bool) Order::first()->owner_unverified);
    }

    public function test_guest_with_an_existing_email_gets_the_same_answer_and_no_new_account(): void
    {
        $existing = $this->customer(['email' => 'known@mail.test']);
        $usersBefore = User::count();

        $known = $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'Known Person', 'email' => 'known@mail.test'])->assertOk()->json('data');
        $fresh = $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'Fresh Person', 'email' => 'fresh@mail.test'])->assertOk()->json('data');

        $this->assertSame(array_keys($known), array_keys($fresh), 'no account enumeration through the buyer step');
        $this->assertSame($known['status'], $fresh['status']);
        $this->assertSame($usersBefore + 1, User::count(), 'only the new e-mail got an account');
        Mail::assertSent(LoginOtpMail::class, fn ($m) => $m->hasTo($existing->email));
    }

    public function test_staff_and_invalid_buyers_are_refused_with_field_errors(): void
    {
        Role::findOrCreate('admin');
        $this->customer(['email' => 'staff@mail.test'])->assignRole('admin');
        config(['checkout.blocked_email_domains' => ['example.com']]);

        $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'Staff Person', 'email' => 'staff@mail.test'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'This email belongs to a staff account. Please use a different email address, or sign in with your password.');
        $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'R2D2 <script>', 'email' => 'not-an-email', 'phone' => 'call me'])
            ->assertStatus(422)->assertJsonValidationErrors(['full_name', 'email', 'phone']);
        $this->postJson('/api/v1/checkout/buyer', ['full_name' => 'Bot Person', 'email' => 'bot@example.com'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Please use a real email address.');
        $this->postJson('/api/v1/checkout/buyer', [])->assertStatus(422)->assertJsonValidationErrors(['full_name', 'email']);

        Mail::assertNothingSent();
    }

    public function test_signed_in_buyer_always_uses_the_account_email(): void
    {
        [$user, $token] = $this->customerWithToken(['email' => 'me@mail.test']);

        $this->bearer($token)->postJson('/api/v1/checkout/buyer', ['full_name' => 'Me Myself', 'email' => ''])
            ->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.buyer.email', 'me@mail.test');
        $this->bearer($token)->postJson('/api/v1/checkout/buyer', ['full_name' => 'Me Myself', 'email' => 'someone.else@mail.test'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        Mail::assertNothingSent();
    }

    /* ================================================================ order placement */

    public function test_order_is_placed_through_the_website_service_with_server_prices_and_holders(): void
    {
        PromoCode::create(['code' => 'SAVE50', 'discount_type' => 'fixed', 'discount_value' => 50, 'is_active' => true]);
        EventFee::create(['event_id' => $this->event->id, 'name' => 'Service', 'fee_type' => 'percentage', 'value' => 10]);
        [$user, $token] = $this->customerWithToken(['email' => 'buyer@mail.test']);

        $body = $this->orderBody([$this->ga->id => 1, $this->vip->id => 1], ['promo_code' => 'save50']);
        $body['attendees'][1]['gender'] = 'male'; // the VIP ticket is female-only: the ticket decides
        $res = $this->place($token, $body)->assertCreated()->assertJsonPath('data.next_action', 'pay')->assertJsonPath('data.replayed', false);

        $order = Order::with('items')->firstOrFail();
        $this->assertSame('mobile_app', $order->origin);
        $this->assertSame($user->id, $order->user_id);
        $this->assertEquals(700, (float) $order->subtotal_amount);
        $this->assertEquals(50, (float) $order->discount_amount);
        $this->assertEquals(720, (float) $order->total_amount); // 700 - 50 + 10% of 700
        $this->assertSame('720.00', $res->json('data.order.total.amount'));
        $this->assertSame(['Holder One', 'Holder Two'], $order->items->pluck('holder_name')->all());
        $this->assertSame('female', $order->items[1]->holder_gender);
        $this->assertSame(1, (int) PromoCode::where('code', 'SAVE50')->value('used_count'));
        $this->assertSame('buyer@mail.test', $order->customer->email);

        $json = json_encode($res->json());
        $this->assertStringNotContainsString((string) $order->payment_link_token, $json, 'the payment link token never reaches the app');
        $this->assertSame(0, PaymentAttempt::count(), 'placing an order does not contact a gateway');
    }

    public function test_idempotency_key_makes_retries_harmless(): void
    {
        [, $token] = $this->customerWithToken();
        $body = $this->orderBody([$this->ga->id => 2]);
        $key = 'retry-key-'.Str::random(20);

        $first = $this->place($token, $body, $key)->assertCreated()->json('data.order.order_number');
        $second = $this->place($token, $body, $key)->assertOk()->assertJsonPath('data.replayed', true)->json('data.order.order_number');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::count());

        $body['attendees'][0]['name'] = 'Someone Else';
        $this->place($token, $body, $key)->assertStatus(409)->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertSame(1, Order::count());

        $this->flushHeaders();
        $this->bearer($token)->postJson('/api/v1/checkout/orders', $body)->assertStatus(400)->assertJsonPath('code', 'idempotency_key_required');
        $this->bearer($token)->withHeader('Idempotency-Key', 'short')->postJson('/api/v1/checkout/orders', $body)->assertStatus(400);
    }

    public function test_a_key_belongs_to_one_customer_only(): void
    {
        [, $tokenA] = $this->customerWithToken();
        $this->place($tokenA, $this->orderBody([$this->ga->id => 1]), 'shared-key-1234567890')->assertCreated();
        $this->app['auth']->forgetGuards();

        [, $tokenB] = $this->customerWithToken();
        $this->place($tokenB, $this->orderBody([$this->ga->id => 1]), 'shared-key-1234567890')->assertCreated()->assertJsonPath('data.replayed', false);
        $this->assertSame(2, Order::count());
    }

    public function test_a_placement_already_running_for_the_customer_is_not_duplicated(): void
    {
        [$user, $token] = $this->customerWithToken();
        $lock = Cache::lock('api-checkout:'.$user->id, 30);
        $this->assertTrue($lock->get());

        $this->place($token, $this->orderBody([$this->ga->id => 1]))->assertStatus(429)->assertJsonPath('code', 'checkout_in_progress');
        $this->assertSame(0, Order::count());
        $lock->release();
    }

    public function test_price_change_since_the_review_refuses_the_order(): void
    {
        [, $token] = $this->customerWithToken();
        PromoCode::create(['code' => 'LIMIT', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true]);
        $body = $this->orderBody([$this->ga->id => 1], ['promo_code' => 'LIMIT']);

        $this->ga->update(['price' => 260]);

        $this->place($token, $body)->assertStatus(409)->assertJsonPath('code', 'price_changed');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) PromoCode::where('code', 'LIMIT')->value('used_count'));
    }

    public function test_promo_that_ran_out_meanwhile_is_reported_on_the_field(): void
    {
        [, $token] = $this->customerWithToken();
        PromoCode::create(['code' => 'ONCE', 'discount_type' => 'percent', 'discount_value' => 10, 'is_active' => true, 'usage_limit' => 1]);
        $body = $this->orderBody([$this->ga->id => 1], ['promo_code' => 'ONCE']);
        PromoCode::where('code', 'ONCE')->update(['used_count' => 1]);

        $this->place($token, $body)->assertStatus(422)->assertJsonPath('errors.promo_code.0', 'Promo code usage limit reached.');
        $this->assertSame(0, Order::count());
    }

    public function test_attendee_and_buyer_errors_are_reported_per_field_and_nothing_is_created(): void
    {
        [, $token] = $this->customerWithToken();
        $body = $this->orderBody([$this->ga->id => 2]);
        $body['attendees'][0] = ['name' => 'Bad 123', 'email' => 'nope', 'phone' => 'x', 'gender' => 'other', 'social_profile' => ''];
        $body['buyer']['full_name'] = '';
        $body['payment_method'] = 'not_a_method';

        $this->place($token, $body)->assertStatus(422)->assertJsonValidationErrors([
            'attendees.0.name', 'attendees.0.email', 'attendees.0.phone', 'attendees.0.gender', 'attendees.0.social_profile',
            'buyer.full_name', 'payment_method',
        ])->assertJsonMissingValidationErrors(['attendees.1.name']);

        $body = $this->orderBody([$this->ga->id => 2]);
        array_pop($body['attendees']);
        $this->place($token, $body)->assertStatus(422)->assertJsonPath('errors.attendees.0', 'Please fill attendee data for all selected tickets.');

        $this->nothingWasCreated();
    }

    public function test_couple_tickets_need_one_holder_each(): void
    {
        [, $token] = $this->customerWithToken();
        $body = $this->orderBody([$this->couple->id => 2]);
        $body['attendees'][1]['gender'] = 'female';

        $this->place($token, $body)->assertCreated();
        $this->assertSame(['male', 'female'], Order::first()->items()->orderBy('id')->pluck('holder_gender')->all());
    }

    public function test_sold_out_while_checking_out_sends_the_customer_back_to_tickets(): void
    {
        [, $token] = $this->customerWithToken();
        $body = $this->orderBody([$this->ga->id => 1]);
        $this->ga->update(['status' => 'sold_out']);

        $this->place($token, $body)->assertStatus(409)->assertJsonPath('code', 'selection_unavailable');
        $this->nothingWasCreated();
    }

    public function test_approval_events_create_a_pending_approval_order_without_payment(): void
    {
        $this->event->update(['requires_booking_approval' => true]);
        [, $token] = $this->customerWithToken();

        $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)
            ->assertOk()->assertJsonPath('data.requires_approval', true)->assertJsonPath('data.methods', []);

        $body = $this->orderBody([$this->ga->id => 1]);
        unset($body['payment_method']);
        $number = $this->place($token, $body)->assertCreated()->assertJsonPath('data.next_action', 'await_approval')->json('data.order.order_number');

        $order = Order::first();
        $this->assertSame('pending_approval', $order->status);
        $this->assertNull($order->payment_link_token);
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(409)->assertJsonPath('code', 'not_payable');
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()->assertJsonPath('data.state', 'review');
    }

    public function test_guests_cannot_place_orders_or_pay(): void
    {
        $this->withHeader('Idempotency-Key', Str::random(32))->postJson('/api/v1/checkout/orders', $this->orderBody([$this->ga->id => 1]))->assertStatus(401);
        $this->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)->assertStatus(401);
        $this->postJson('/api/v1/me/orders/123/payment-session')->assertStatus(401);
        $this->assertSame(0, Order::count());
    }

    public function test_payment_methods_never_expose_configuration(): void
    {
        $this->makeMethod('paymob', 'paymob_card', ['api_key' => 'SECRET-KEY', 'iframe_id' => '1', 'integration_id' => '2', 'hmac_secret' => 'SECRET-HMAC']);
        [, $token] = $this->customerWithToken();

        $res = $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)->assertOk();
        $this->assertContains('fake_card', array_column($res->json('data.methods'), 'code'));
        $this->assertStringNotContainsString('SECRET', $res->getContent());
        $this->assertNull($res->json('data.checkout_token'), 'routing off: no reservation');
    }

    /* ================================================================ payment hand-off & status */

    public function test_full_booking_payment_success_and_ticket_issuance(): void
    {
        [$user, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 2]))->assertCreated()->json('data.order.order_number');

        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()
            ->assertJsonPath('data.state', 'unpaid')->assertJsonPath('data.can_pay', true)->assertJsonPath('data.tickets_ready', false);
        $this->app['auth']->forgetGuards();

        $attempt = $this->openPayment($user, $token, $number);
        $this->assertSame('initiated', $attempt->status);
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()->assertJsonPath('data.state', 'pending');
        $this->app['auth']->forgetGuards();

        $this->completeFake($user, $attempt, 'paid');

        Cache::flush(); // the 2-second refresh throttle
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()
            ->assertJsonPath('data.state', 'paid')->assertJsonPath('data.tickets_ready', true)->assertJsonPath('data.can_pay', false);

        $this->assertSame(2, IssuedTicket::count());
        $this->bearer($token)->getJson('/api/v1/me/tickets')->assertOk()->assertJsonCount(2, 'data');

        // Asking again never issues twice; paying again is refused.
        Cache::flush();
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk();
        $this->assertSame(2, IssuedTicket::count());
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(409)->assertJsonPath('code', 'already_paid');
    }

    public function test_failed_then_retried_payment_and_pending_state(): void
    {
        [$user, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');
        $this->app['auth']->forgetGuards();

        $first = $this->openPayment($user, $token, $number);
        $this->completeFake($user, $first, 'failed');
        Cache::flush();
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()
            ->assertJsonPath('data.state', 'failed')->assertJsonPath('data.can_pay', true)->assertJsonPath('data.order_status', 'pending_payment');
        $this->app['auth']->forgetGuards();

        $second = $this->openPayment($user, $token, $number);
        $this->assertNotSame($first->id, $second->id, 'a retry is a new attempt');
        $this->completeFake($user, $second, 'pending');
        Cache::flush();
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()
            ->assertJsonPath('data.state', 'pending')->assertJsonPath('data.poll_after_seconds', 3);
        $this->assertSame(0, IssuedTicket::count());

        $this->completeFake($user, $second, 'paid');
        Cache::flush();
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()->assertJsonPath('data.state', 'paid');
        $this->assertSame(1, IssuedTicket::count());
    }

    /**
     * B2 lifecycle steps 1–15 in one journey, FAKE gateway (this is not a sandbox run — see docs/mobile/16-payments-sandbox.md):
     * booking → pay → failure → retry → pending → recovery by reconcile → paid → tickets once → app shows them →
     * duplicate status checks / reconcile / retry-issuance / duplicate placement never duplicate orders or tickets.
     */
    public function test_payment_lifecycle_steps_1_to_15_never_duplicate_orders_or_tickets(): void
    {
        [$user, $token] = $this->customerWithToken();
        $key = Str::random(32);
        $body = $this->orderBody([$this->ga->id => 2]);

        // 1. booking (twice with the same idempotency key = one order)
        $number = $this->place($token, $body, $key)->assertCreated()->json('data.order.order_number');
        $this->place($token, $body, $key)->assertSuccessful()->assertJsonPath('data.order.order_number', $number);
        $this->assertSame(1, Order::count());
        $this->app['auth']->forgetGuards();

        // 2–3. pay → the gateway reports a failure → order stays payable, no tickets
        $first = $this->openPayment($user, $token, $number);
        $this->completeFake($user, $first, 'failed');
        Cache::flush();
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertJsonPath('data.state', 'failed')->assertJsonPath('data.can_pay', true);
        $this->assertSame(0, IssuedTicket::count());
        $this->app['auth']->forgetGuards();

        // 4–6. retry → pending (customer closed the browser) → still no tickets, reconcile leaves it pending
        $second = $this->openPayment($user, $token, $number);
        $this->assertNotSame($first->id, $second->id);
        $this->completeFake($user, $second, 'pending');
        $this->travel(5)->minutes();
        $this->artisan('orders:reconcile-payments')->assertSuccessful();
        $this->assertSame('pending_payment', Order::first()->status);
        $this->assertSame(0, IssuedTicket::count());

        // 7–9. the gateway now confirms; nobody comes back to the app: the reconcile job recovers it → paid, tickets issued once
        $this->completeFake($user, $second, 'paid');
        $this->artisan('orders:reconcile-payments')->assertSuccessful();
        $this->assertSame('paid', Order::first()->status);
        $this->assertSame(2, IssuedTicket::count());

        // 10–14. duplicate "callbacks": status polls, more reconcile runs, the issuance retry job, the simulator again
        foreach (range(1, 3) as $i) {
            Cache::flush();
            $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk()->assertJsonPath('data.state', 'paid')->assertJsonPath('data.tickets_ready', true);
            $this->app['auth']->forgetGuards();
            $this->artisan('orders:reconcile-payments')->assertSuccessful();
            $this->artisan('orders:retry-ticket-issuance')->assertSuccessful();
        }
        $this->actingAs($user, 'web')->post(route('front.payments.fake.complete', $second), ['outcome' => 'paid']);
        $this->app['auth']->forgetGuards();

        // 15. exactly one order, one paid attempt, two tickets; the app shows them; paying again is refused
        $this->assertSame(1, Order::count());
        $this->assertSame(1, PaymentAttempt::query()->where('status', 'paid')->count());
        $this->assertSame(2, IssuedTicket::count());
        $this->bearer($token)->getJson('/api/v1/me/tickets')->assertOk()->assertJsonCount(2, 'data');
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(409)->assertJsonPath('code', 'already_paid');

        // The staging evidence command agrees, and refuses to run in production.
        $this->artisan('payments:sandbox-report', ['order_number' => $number])->assertSuccessful();
        $this->app['env'] = 'production';
        $this->artisan('payments:sandbox-report', ['order_number' => $number])->assertFailed();
    }

    public function test_the_app_cannot_mark_an_order_paid(): void
    {
        [$user, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');

        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-status", ['state' => 'paid'])->assertStatus(405);
        $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status?state=paid&success=true")->assertOk()->assertJsonPath('data.state', 'unpaid');
        $this->assertSame('pending_payment', Order::first()->status);
    }

    public function test_forged_gateway_callback_does_not_pay_a_mobile_order(): void
    {
        config(['payments.paymob.hmac_secret' => 'topsecret']);
        $this->makeMethod('paymob', 'paymob_card', ['api_key' => 'k', 'iframe_id' => '1', 'integration_id' => '2']);
        [, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1], ['payment_method' => 'paymob_card']))->assertCreated()->json('data.order.order_number');
        $order = Order::first();
        PaymentAttempt::create(['order_id' => $order->id, 'provider' => 'paymob', 'method_code' => 'paymob_card', 'reference' => $number, 'amount' => 200, 'status' => 'initiated']);

        $this->postJson(route('front.paymob.callback').'?hmac=deadbeef', ['obj' => ['id' => 1, 'success' => true, 'order' => ['merchant_order_id' => $number]]])->assertStatus(403);

        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertSame(0, IssuedTicket::count());
    }

    public function test_handoff_link_is_signed_single_use_short_lived_and_owner_bound(): void
    {
        [$user, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');
        $order = Order::first();

        $session = $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertOk()->json('data');
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString($order->payment_link_token, $session['url']);
        $this->assertArrayHasKey('expires_at', $session);

        // Tampered: 403. First use: redirect into the website's payment route. Second use: refused.
        $this->get($session['url'].'x')->assertStatus(403);
        $this->get($session['url'])->assertRedirect(route('front.orders.payment.gateway', ['order' => $order, 'token' => $order->payment_link_token, 'method' => 'fake_card']))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($session['url'])->assertStatus(410);

        // Expired.
        $late = $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->json('data.url');
        $this->app['auth']->forgetGuards();
        $this->travel(11)->minutes();
        $this->get($late)->assertStatus(403);
    }

    public function test_other_customers_orders_are_invisible(): void
    {
        [$owner, $ownerToken] = $this->customerWithToken();
        $number = $this->place($ownerToken, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');
        $this->app['auth']->forgetGuards();

        [, $intruder] = $this->customerWithToken();
        $this->bearer($intruder)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(404);
        $this->bearer($intruder)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertStatus(404);
        $this->bearer($intruder)->getJson("/api/v1/me/orders/{$number}/payment-methods")->assertStatus(404);
        $this->bearer($intruder)->getJson("/api/v1/me/orders/{$number}")->assertStatus(404);
    }

    public function test_expired_unpaid_order_is_cancelled_by_the_existing_rule_and_not_reopened(): void
    {
        [, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');

        $this->travel(SystemSettings::pendingPaymentTimeoutMinutes() + 5)->minutes();

        $this->bearer($token)->getJson('/api/v1/me/orders/'.$number)->assertOk()->assertJsonPath('data.can_pay', false)->assertJsonPath('data.payment_overdue', true);
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(409)->assertJsonPath('code', 'payment_expired');
        $this->assertSame('canceled', Order::first()->status);
    }

    public function test_pending_order_can_be_resumed_with_another_method(): void
    {
        $this->makeMethod('fake', 'fake_wallet');
        [$user, $token] = $this->customerWithToken();
        $number = $this->place($token, $this->orderBody([$this->ga->id => 1]))->json('data.order.order_number');

        $methods = $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-methods")->assertOk()->json('data');
        $this->assertTrue($methods['can_pay']);
        $this->assertContains('fake_wallet', array_column($methods['methods'], 'code'));

        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session", ['payment_method' => 'fake_wallet'])->assertOk()->assertJsonPath('data.payment_method', 'fake_wallet');
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session", ['payment_method' => 'bogus'])->assertStatus(422);
    }

    /* ================================================================ routing (agent assignment) */

    public function test_routing_reservation_is_bound_to_the_customer(): void
    {
        SystemSettings::set('payment_routing_enabled', true);
        [, $token] = $this->customerWithToken();

        $res = $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)->assertOk();
        $checkoutToken = $res->json('data.checkout_token');
        $this->assertNotNull($checkoutToken);
        $this->assertSame($checkoutToken, $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug.'&checkout_token='.$checkoutToken)->json('data.checkout_token'), 'refresh reuses the reservation');
        $this->app['auth']->forgetGuards();

        [, $other] = $this->customerWithToken();
        $this->place($other, $this->orderBody([$this->ga->id => 1], ['checkout_token' => $checkoutToken]))->assertStatus(409)->assertJsonPath('code', 'payment_options_changed');
        $this->app['auth']->forgetGuards();

        $this->place($token, $this->orderBody([$this->ga->id => 1], ['checkout_token' => $checkoutToken]))->assertCreated();
        $this->assertSame(Order::first()->id, CheckoutRouting::where('token', $checkoutToken)->value('consumed_order_id'));
    }
}
