<?php

namespace Tests\Feature\Api\V1;

use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Ticket;
use App\Services\TicketIssuanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

class CustomerDataApiTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
    }

    /* ------------------------------------------------------------ profile */

    public function test_me_returns_only_the_customer_s_own_safe_profile(): void
    {
        [$user, $token] = $this->customerWithToken(['name' => 'Mona', 'phone' => '+201000000777']);
        $this->paidOrderWithTickets($user, people: 2);

        $response = $this->bearer($token)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.name', 'Mona')
            ->assertJsonPath('data.phone', '+201000000777')
            ->assertJsonPath('data.stats.orders', 1)
            ->assertJsonPath('data.stats.tickets', 2);

        foreach (['password', 'remember_token', 'last_login_ip', 'affiliate_code', 'roles', 'permissions', 'allowed_payment_methods'] as $field) {
            $response->assertJsonMissingPath('data.'.$field);
        }
    }

    /* ------------------------------------------------------------ orders */

    public function test_my_orders_lists_only_portal_visible_orders(): void
    {
        [$user, $token] = $this->customerWithToken();
        $mine = $this->paidOrderWithTickets($user);
        $pending = $this->makePendingOrder($user);
        $unverified = $this->paidOrderWithTickets($user, orderOverrides: ['owner_unverified' => true]); // placed before the mailbox was proven
        $strangers = $this->paidOrderWithTickets($this->customer());

        $numbers = collect($this->bearer($token)->getJson('/api/v1/me/orders')->assertOk()->json('data'))->pluck('order_number');

        $this->assertEqualsCanonicalizing([$mine->order_number, $pending->order_number], $numbers->all());
        $this->assertNotContains($unverified->order_number, $numbers);
        $this->assertNotContains($strangers->order_number, $numbers);
    }

    public function test_order_filters_match_the_website_tabs(): void
    {
        [$user, $token] = $this->customerWithToken();
        $paid = $this->paidOrderWithTickets($user);
        $pending = $this->makePendingOrder($user);
        $failed = $this->makePendingOrder($user);
        PaymentAttempt::create(['order_id' => $failed->id, 'provider' => 'fake', 'method_code' => 'fake_card', 'amount' => 200, 'currency' => 'EGP', 'status' => 'failed', 'internal_reference' => PaymentAttempt::newInternalReference()]);
        $refunded = $this->makePendingOrder($user);
        $refunded->forceFill(['status' => 'refunded'])->save();

        $tab = fn (string $s) => collect($this->bearer($token)->getJson('/api/v1/me/orders?status='.$s)->assertOk()->json('data'))->pluck('order_number')->all();

        $this->assertSame([$paid->order_number], $tab('paid'));
        $this->assertSame([$pending->order_number], $tab('pending'));
        $this->assertSame([$failed->order_number], $tab('failed'));
        $this->assertSame([$refunded->order_number], $tab('refunded'));
        $this->bearer($token)->getJson('/api/v1/me/orders?status=bogus')->assertStatus(422);
    }

    public function test_order_details_are_owner_only_and_hide_payment_internals(): void
    {
        [$user, $token] = $this->customerWithToken();
        $order = $this->paidOrderWithTickets($user, people: 2);
        PaymentAttempt::create(['order_id' => $order->id, 'provider' => 'fake', 'method_code' => 'fake_card', 'amount' => 200, 'currency' => 'EGP', 'status' => 'succeeded', 'internal_reference' => PaymentAttempt::newInternalReference(), 'transaction_id' => 'TXN-SECRET-1']);

        $response = $this->bearer($token)->getJson('/api/v1/me/orders/'.$order->order_number)->assertOk()
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.status_label', 'Paid')
            ->assertJsonPath('data.total.amount', '200.00')
            ->assertJsonPath('data.invoice_available', true)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonCount(2, 'data.tickets');

        $json = json_encode($response->json());
        foreach ([$order->payment_link_token, 'TXN-SECRET-1', 'payment_link_token', 'internal_reference', 'assigned_user_id', 'exclude_from_statistics', 'affiliate', $order->issuedTickets->first()->ticket_number] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $json);
        }

        // Somebody else's order simply does not exist.
        [, $otherToken] = $this->customerWithToken();
        $this->app['auth']->forgetGuards();
        $this->bearer($otherToken)->getJson('/api/v1/me/orders/'.$order->order_number)->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_order_fees_use_the_stored_breakdown_and_reconcile_legacy_orders(): void
    {
        [$user, $token] = $this->customerWithToken();

        $withBreakdown = $this->paidOrderWithTickets($user, people: 2, orderOverrides: [
            'total_amount' => 210, 'fees_breakdown' => [['name' => 'Service fee', 'type' => 'percentage', 'value' => 5, 'amount' => 10]],
        ]);
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$withBreakdown->order_number)->assertOk()
            ->assertJsonCount(1, 'data.pricing.fees')
            ->assertJsonPath('data.pricing.fees.0.name', 'Service fee')
            ->assertJsonPath('data.pricing.fees.0.amount.amount', '10.00')
            ->assertJsonMissingPath('data.pricing.fees.0.derived');

        // Legacy order: no breakdown stored, total includes fees → one derived line so the summary adds up.
        $legacy = $this->paidOrderWithTickets($user, people: 2, orderOverrides: ['total_amount' => 215, 'fees_breakdown' => null]);
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$legacy->order_number)->assertOk()
            ->assertJsonCount(1, 'data.pricing.fees')
            ->assertJsonPath('data.pricing.fees.0.amount.amount', '15.00')
            ->assertJsonPath('data.pricing.fees.0.derived', true);

        // No fees at all → no fee lines.
        $plain = $this->paidOrderWithTickets($user, people: 2);
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$plain->order_number)->assertOk()->assertJsonCount(0, 'data.pricing.fees');
    }

    public function test_order_listing_never_writes(): void
    {
        [$user, $token] = $this->customerWithToken();
        $overdue = $this->makePendingOrder($user);
        $overdue->forceFill(['payment_timeout_started_at' => now()->subDays(2), 'payment_timeout_minutes' => 30])->save();

        $this->bearer($token)->getJson('/api/v1/me/orders')->assertOk()->assertJsonPath('data.0.payment_overdue', true);
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$overdue->order_number)->assertOk();

        $this->assertSame('pending_payment', $overdue->fresh()->status); // no expiry sweep from the API
        $this->assertSame($overdue->updated_at->toIso8601String(), $overdue->fresh()->updated_at->toIso8601String());
    }

    /* ------------------------------------------------------------ tickets */

    public function test_ticket_list_contains_own_tickets_without_qr_payloads(): void
    {
        [$user, $token] = $this->customerWithToken();
        $order = $this->paidOrderWithTickets($user, people: 2);
        $this->paidOrderWithTickets($this->customer());
        $this->makePendingOrder($user); // unpaid orders have no visible tickets

        $response = $this->bearer($token)->getJson('/api/v1/me/tickets')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);

        foreach ($response->json('data') as $ticket) {
            $this->assertSame('visible', $ticket['qr']['state']);
            $this->assertArrayNotHasKey('payload', $ticket['qr']);
            $this->assertSame(['buyer'], $ticket['relationship']);
            $this->assertSame($order->order_number, $ticket['order_number']);
        }

        $json = json_encode($response->json());
        foreach ($order->issuedTickets as $issued) {
            $this->assertStringNotContainsString($issued->ticket_number, $json);
        }
    }

    public function test_single_ticket_returns_the_qr_payload_only_to_its_owner(): void
    {
        [$user, $token] = $this->customerWithToken();
        $ticket = $this->paidOrderWithTickets($user, people: 1)->issuedTickets->first();

        $this->bearer($token)->getJson('/api/v1/me/tickets/'.$ticket->uuid)->assertOk()
            ->assertJsonPath('data.id', $ticket->uuid)
            ->assertJsonPath('data.status', 'valid')
            ->assertJsonPath('data.qr.state', 'visible')
            ->assertJsonPath('data.qr.payload', $ticket->ticket_number)
            ->assertHeader('Cache-Control', 'no-store, private');

        [, $otherToken] = $this->customerWithToken();
        $this->app['auth']->forgetGuards();
        $this->bearer($otherToken)->getJson('/api/v1/me/tickets/'.$ticket->uuid)->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson('/api/v1/me/tickets/'.$ticket->uuid)->assertUnauthorized();
    }

    public function test_used_canceled_and_refunded_tickets_never_expose_the_qr(): void
    {
        [$user, $token] = $this->customerWithToken();
        [$used, $canceled, $refunded] = $this->paidOrderWithTickets($user, people: 3, orderOverrides: ['status' => 'partially_refunded'])->issuedTickets->all();

        Ticket::where('ticket_number', $used->ticket_number)->update(['status' => 'checked_in', 'checked_in_at' => now()]);
        Ticket::where('ticket_number', $canceled->ticket_number)->update(['status' => 'canceled', 'canceled_at' => now()]);
        Ticket::where('ticket_number', $refunded->ticket_number)->update(['status' => 'canceled', 'canceled_at' => now(), 'cancellation_source' => Ticket::SOURCE_REFUND]);

        foreach ([[$used, 'used'], [$canceled, 'canceled'], [$refunded, 'refunded']] as [$ticket, $status]) {
            $this->bearer($token)->getJson('/api/v1/me/tickets/'.$ticket->uuid)->assertOk()
                ->assertJsonPath('data.status', $status)
                ->assertJsonPath('data.qr.state', 'unavailable')
                ->assertJsonPath('data.qr.reason', $status)
                ->assertJsonPath('data.qr.payload', null);
        }
    }

    public function test_verified_gift_holder_sees_only_their_ticket_and_unverified_holder_sees_nothing(): void
    {
        $buyer = $this->customer();
        $order = $this->paidOrderWithTickets($buyer, people: 2);
        $gifted = $order->issuedTickets->first();

        [$holder, $holderToken] = $this->customerWithToken(['email' => $gifted->holder_email]);
        $this->bearer($holderToken)->getJson('/api/v1/me/tickets')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $gifted->uuid)
            ->assertJsonPath('data.0.relationship', ['holder'])
            ->assertJsonPath('data.0.order_number', null)
            ->assertJsonPath('data.0.price', null);
        $this->bearer($holderToken)->getJson('/api/v1/me/orders/'.$order->order_number)->assertNotFound(); // the order stays the buyer's

        [, $unverifiedToken] = $this->customerWithToken(['email' => $order->issuedTickets->last()->holder_email, 'email_verified_at' => null]);
        $this->app['auth']->forgetGuards();
        $this->bearer($unverifiedToken)->getJson('/api/v1/me/tickets')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_tickets_issued_by_the_real_issuance_service_are_served_identically(): void
    {
        [$user, $token] = $this->customerWithToken();
        $order = $this->makePendingOrder($user, people: 2);
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        app(TicketIssuanceService::class)->issueIfPaid($order->fresh());

        $this->assertSame(2, IssuedTicket::where('order_id', $order->id)->count());
        $ticket = IssuedTicket::where('order_id', $order->id)->first();

        $this->bearer($token)->getJson('/api/v1/me/tickets/'.$ticket->uuid)->assertOk()->assertJsonPath('data.qr.payload', $ticket->ticket_number);
    }

    public function test_upcoming_and_past_ticket_tabs_follow_the_event_status(): void
    {
        [$user, $token] = $this->customerWithToken();
        $this->paidOrderWithTickets($user, $this->makeEvent(['name' => 'Next']), people: 1);
        $past = $this->paidOrderWithTickets($user, $this->makeEvent(['name' => 'Done', 'status' => 'sold_out']), people: 1);

        $this->assertSame(['Next'], collect($this->bearer($token)->getJson('/api/v1/me/tickets?when=upcoming')->json('data'))->pluck('event.name')->all());
        $pastJson = $this->bearer($token)->getJson('/api/v1/me/tickets?when=past')->json('data');
        $this->assertSame(['Done'], collect($pastJson)->pluck('event.name')->all());
        $this->assertSame('event_ended', $pastJson[0]['status']);
        $this->assertCount(2, $this->bearer($token)->getJson('/api/v1/me/tickets?when=all')->json('data'));
        $this->assertNotNull($past);
    }

    public function test_api_reads_change_no_order_or_ticket_records(): void
    {
        [$user, $token] = $this->customerWithToken();
        $order = $this->paidOrderWithTickets($user, people: 2);
        $before = [Order::query()->get()->toJson(), IssuedTicket::query()->get()->toJson(), Ticket::query()->get()->toJson()];

        $this->bearer($token)->getJson('/api/v1/me/orders')->assertOk();
        $this->bearer($token)->getJson('/api/v1/me/orders/'.$order->order_number)->assertOk();
        $this->bearer($token)->getJson('/api/v1/me/tickets')->assertOk();
        $this->bearer($token)->getJson('/api/v1/me/tickets/'.$order->issuedTickets->first()->uuid)->assertOk();

        $this->assertSame($before, [Order::query()->get()->toJson(), IssuedTicket::query()->get()->toJson(), Ticket::query()->get()->toJson()]);
    }
}
