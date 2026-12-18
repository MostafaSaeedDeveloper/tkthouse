<?php

namespace Tests\Feature\Api\V1;

use App\Models\Event;
use App\Models\EventTicket;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\BuildsMerchantAccounts;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * The app's booking flow through a Fawaterk API v3 merchant account, against the MOCK of the documented v3 contract
 * (tests/Support/BuildsMerchantAccounts.php). Nothing here contacts Fawaterk. It proves that the mobile hand-off uses the
 * website's PaymentService (so v3 attempts are created, bound and verified exactly as for website orders) and that the
 * app only ever learns "paid" from Laravel's verified status — never from the return redirect.
 */
class MobileFawaterakV3Test extends TestCase
{
    use BuildsMerchantAccounts, BuildsMobileApiFixtures, RefreshDatabase;

    private Event $event;
    private EventTicket $ga;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mobile.checkout.enabled' => true, 'payments.fawaterak.verified' => true]);
        Mail::fake();
        Notification::fake();
        Cache::flush();
        $this->fakeProviders();

        $this->makeMethod('fawaterak', 'fawaterak_card', ['api_key' => 'L', 'provider_key' => '2']);
        $account = $this->v3Account();
        SystemSettings::set('default_payment_account_id', $account->id);

        $this->event = $this->makeEvent(['name' => 'V3 Night']);
        $this->ga = $this->makeTicket($this->event, ['name' => 'GA', 'price' => 150, 'max_per_order' => 4]);
    }

    private function placeOrder(string $token): string
    {
        $this->app['auth']->forgetGuards();
        $items = [['ticket_type_id' => $this->ga->id, 'quantity' => 2]];
        $total = (float) $this->withoutHeader('Authorization')->postJson('/api/v1/checkout/quote', ['event' => $this->event->slug, 'items' => $items])
            ->assertOk()->json('data.total.amount');

        $methods = $this->bearer($token)->getJson('/api/v1/checkout/payment-methods?event='.$this->event->slug)->assertOk()->json('data.methods');
        $this->assertContains('fawaterak_card', collect($methods)->pluck('code')->all(), 'the v3 card method is offered to the app');
        $this->assertStringNotContainsString('csecret', json_encode($methods));

        return $this->bearer($token)->withHeader('Idempotency-Key', Str::random(32))->postJson('/api/v1/checkout/orders', [
            'event' => $this->event->slug,
            'items' => $items,
            'buyer' => ['full_name' => 'Buyer Person', 'email' => '', 'phone' => '+201000000000'],
            'attendees' => [
                ['name' => 'Holder One', 'email' => 'holder1@mail.test', 'phone' => '+20 100 000 001', 'gender' => 'male', 'social_profile' => '@h1'],
                ['name' => 'Holder Two', 'email' => 'holder2@mail.test', 'phone' => '+20 100 000 002', 'gender' => 'male', 'social_profile' => '@h2'],
            ],
            'payment_method' => 'fawaterak_card',
            'expected_total' => $total,
        ])->assertCreated()->json('data.order.order_number');
    }

    /** Opens the hand-off link exactly as the in-app browser does; the website's gateway route starts the v3 attempt. */
    private function openPayment(string $token, string $number): array
    {
        $url = $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertOk()->json('data.url');
        $this->app['auth']->forgetGuards();
        $gateway = $this->withHeaders(['Authorization' => ''])->get($url)->assertRedirect()->headers->get('Location');
        $hosted = $this->get($gateway)->assertRedirect()->headers->get('Location');
        $attempt = PaymentAttempt::query()->whereHas('order', fn ($q) => $q->where('order_number', $number))->latest('id')->firstOrFail();

        return [$attempt, $hosted];
    }

    private function paymentStatus(string $token, string $number)
    {
        Cache::flush(); // the short refresh throttle
        $this->app['auth']->forgetGuards();

        return $this->bearer($token)->getJson("/api/v1/me/orders/{$number}/payment-status")->assertOk();
    }

    public function test_app_order_pays_through_a_v3_account_and_is_marked_paid_only_by_server_verification(): void
    {
        [, $token] = $this->customerWithToken();
        $number = $this->placeOrder($token);

        [$attempt, $hosted] = $this->openPayment($token, $number);
        $this->assertSame('v3', $attempt->api_version, 'the attempt is bound to the API that created it');
        $this->assertSame('fawaterak', $attempt->provider);
        $this->assertSame(300.0, (float) $attempt->amount, 'the amount is the server price');
        $this->assertStringStartsWith('https://', (string) $hosted);
        $create = collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'))['data'];
        $this->assertStringContainsString('/payments/fawaterak/callback/', $create['redirectionUrls']['successUrl'], 'the website return URL, as for website orders');
        $this->assertSame(300.0, (float) $create['cartTotal']);

        // Coming back through the "success" return URL before Fawaterk reports the payment pays nothing: Laravel asks
        // the v3 API (mock: not paid) instead of trusting the redirect.
        $this->get($create['redirectionUrls']['successUrl']);
        $this->assertSame('pending_payment', Order::where('order_number', $number)->value('status'));
        $this->assertSame(0, IssuedTicket::count());

        // Coming back to the app (browser closed, or the return page) says nothing about payment until Laravel verifies.
        $this->paymentStatus($token, $number)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.tickets_ready', false);

        // A forged or unsigned webhook does not pay the order.
        $tx = $this->fawV3Pays($attempt);
        $this->postJson(route('front.fawaterak.webhook'), $this->fawV3Webhook($attempt, $tx, 'WRONG-KEY'))->assertStatus(403);
        $this->assertSame('pending_payment', Order::where('order_number', $number)->value('status'));

        // The signed webhook → server-side verification → paid, tickets issued once.
        $this->postJson(route('front.fawaterak.webhook'), $this->fawV3Webhook($attempt, $tx, 'VENDOR-V3'))->assertOk()->assertJson(['outcome' => 'paid']);
        $this->paymentStatus($token, $number)->assertJsonPath('data.state', 'paid')->assertJsonPath('data.tickets_ready', true)->assertJsonPath('data.can_pay', false);
        $this->assertSame(2, IssuedTicket::count());

        // A duplicate webhook and repeated polling never issue twice; paying again is refused.
        $this->postJson(route('front.fawaterak.webhook'), $this->fawV3Webhook($attempt, $tx, 'VENDOR-V3'))->assertOk();
        $this->paymentStatus($token, $number)->assertJsonPath('data.state', 'paid');
        $this->assertSame(2, IssuedTicket::count());
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertStatus(409)->assertJsonPath('code', 'already_paid');
    }

    public function test_unpaid_v3_attempt_stays_pending_when_the_app_polls_and_the_order_can_be_retried(): void
    {
        [, $token] = $this->customerWithToken();
        $number = $this->placeOrder($token);
        [$attempt] = $this->openPayment($token, $number);

        // Polling asks Laravel, which asks the v3 API (mock): not paid → still pending, never paid.
        $this->paymentStatus($token, $number)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.order_status', 'pending_payment');
        $this->assertSame('pending_payment', Order::where('order_number', $number)->value('status'));
        $this->assertSame(0, IssuedTicket::count());

        // A new session for the same order is allowed (no duplicate order is created).
        $this->bearer($token)->postJson("/api/v1/me/orders/{$number}/payment-session")->assertOk();
        $this->assertSame(1, Order::count());

        // Paid later (e.g. the customer finished in the browser after the app was killed): the next poll verifies it.
        $this->fawV3Pays($attempt);
        $this->paymentStatus($token, $number)->assertJsonPath('data.state', 'paid');
        $this->assertSame(2, IssuedTicket::count());
    }
}
