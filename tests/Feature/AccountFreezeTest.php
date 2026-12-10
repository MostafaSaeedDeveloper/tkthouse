<?php

namespace Tests\Feature;

use App\Exceptions\AccountFrozenException;
use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Models\Order;
use App\Services\Account\AccountDeletionService;
use App\Services\Account\AccountDeletionWorkflow;
use App\Services\Auth\EmailChangeService;
use App\Services\Checkout\OrderPlacementService;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * Lifecycle of an account with an open deletion request ("frozen"): the customer may sign in again and keeps read
 * access (orders, tickets, documents, request status), but nothing on the website, in the app or in the shared
 * services can change the account or start a new order until the request is closed.
 */
class AccountFreezeTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
    }

    private function staff(): \App\Models\User
    {
        foreach (['account-deletions.view', 'account-deletions.process'] as $name) {
            \Spatie\Permission\Models\Permission::findOrCreate($name, 'web');
        }
        $user = \App\Models\User::factory()->create(['email' => 'reviewer'.Str::random(6).'@example.test']);
        $user->givePermissionTo(['account-deletions.view', 'account-deletions.process']);

        return $user;
    }

    /** @return array{0: \App\Models\User, 1: string, 2: Order, 3: AccountDeletionRequest} */
    private function frozenCustomer(array $attributes = []): array
    {
        $user = $this->customer(array_merge(['email' => 'frozen@example.test', 'name' => 'Frozen Person', 'password' => 'old-password-1'], $attributes));
        $order = $this->paidOrderWithTickets($user, people: 1);
        [$deletion] = app(AccountDeletionService::class)->request($user, 'app', 'test');
        // The request signed every session out; the customer signs in again (allowed, read-only).
        $token = app(MobileTokenIssuer::class)->issue($user->fresh(), 'Phone again')['token'];

        return [$user->fresh(), $token, $order, $deletion];
    }

    public function test_signing_in_again_gives_read_only_access_to_orders_tickets_documents_and_status(): void
    {
        [$user, $token, $order, $deletion] = $this->frozenCustomer();
        $ticket = $order->issuedTickets()->first();

        $this->bearer($token)->getJson('/api/v1/me')->assertOk();
        $this->bearer($token)->getJson('/api/v1/me/orders')->assertOk()->assertJsonPath('data.0.order_number', $order->order_number);
        $this->bearer($token)->getJson('/api/v1/me/tickets')->assertOk();
        $this->bearer($token)->getJson("/api/v1/me/tickets/{$ticket->uuid}")->assertOk();
        $this->bearer($token)->getJson('/api/v1/me/deletion-request')->assertOk()->assertJsonPath('data.reference', $deletion->reference());

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($user)->get('/account/orders')->assertOk()->assertSee($order->order_number);
        $this->actingAs($user)->get('/account/tickets')->assertOk();
    }

    public function test_api_changes_are_refused_with_deletion_pending(): void
    {
        [$user, $token] = $this->frozenCustomer();

        $this->bearer($token)->patchJson('/api/v1/me', ['name' => 'New Name'])->assertStatus(409)->assertJsonPath('code', 'deletion_pending');
        $this->bearer($token)->postJson('/api/v1/me/email', ['email' => 'other@example.test', 'current_password' => 'old-password-1'])->assertStatus(409)->assertJsonPath('code', 'deletion_pending');
        $this->bearer($token)->postJson('/api/v1/me/email/confirm', ['code' => '123456'])->assertStatus(409);
        $this->bearer($token)->postJson('/api/v1/me/password', ['password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])->assertStatus(409);
        $this->bearer($token)->postJson('/api/v1/me/devices', ['token' => str_repeat('d', 40), 'platform' => 'android'])->assertStatus(409);
        $this->bearer($token)->putJson('/api/v1/me/notification-preferences', ['marketing' => true])->assertStatus(409);

        $fresh = $user->fresh();
        $this->assertSame(['Frozen Person', 'frozen@example.test'], [$fresh->name, $fresh->email]);
        $this->assertSame(0, MobileDevice::query()->count());
        // Removing a device stays allowed (it only reduces what the account can receive).
        $this->bearer($token)->deleteJson('/api/v1/me/devices', ['token' => str_repeat('d', 40)])->assertOk();
    }

    public function test_api_checkout_refuses_new_orders(): void
    {
        config(['mobile.checkout.enabled' => true, 'payments.fake.enabled' => true]);
        [$user, $token] = $this->frozenCustomer();
        $this->makeMethod('fake', 'fake_card');
        $event = $this->makeEvent(['name' => 'Frozen Night']);
        $ticket = $this->makeTicket($event, ['name' => 'GA', 'price' => 100]);
        $before = Order::query()->count();

        $this->bearer($token)->withHeader('Idempotency-Key', Str::random(32))->postJson('/api/v1/checkout/orders', [
            'event' => $event->slug,
            'items' => [['ticket_type_id' => $ticket->id, 'quantity' => 1]],
            'buyer' => ['full_name' => 'Frozen Person', 'email' => '', 'phone' => '+201000000000'],
            'attendees' => [['name' => 'Frozen Person', 'email' => 'frozen@example.test', 'phone' => '+201000000001', 'gender' => 'male', 'social_profile' => '@frozen']],
            'payment_method' => 'fake_card',
            'expected_total' => 100,
        ])->assertStatus(409)->assertJsonPath('code', 'deletion_pending');

        $this->assertSame($before, Order::query()->count());
    }

    public function test_shared_services_refuse_whoever_calls_them(): void
    {
        [$user] = $this->frozenCustomer();
        $event = $this->makeEvent();
        $ticket = $this->makeTicket($event, ['price' => 100]);

        // The website checkout and the app both place orders through this service.
        try {
            app(OrderPlacementService::class)->place($user, $event, collect([['ticket_id' => $ticket->id]]), ['first_name' => 'A', 'last_name' => 'B', 'email' => $user->email], [[]], null, null);
            $this->fail('order placed for a frozen account');
        } catch (AccountFrozenException $e) {
            $this->assertSame('order', $e->action);
        }

        $this->expectException(AccountFrozenException::class);
        app(EmailChangeService::class)->request($user, 'elsewhere@example.test');
    }

    public function test_website_forms_are_refused(): void
    {
        [$user] = $this->frozenCustomer(['passwordless_since' => now()]);

        $this->actingAs($user)->from('/account/profile')->put('/account/profile', ['name' => 'Changed', 'phone' => '123'])
            ->assertRedirect('/account/profile')->assertSessionHasErrors('account');
        $this->actingAs($user)->postJson('/account/email/request', ['email' => 'x@example.test'])->assertStatus(409)->assertJsonPath('ok', false);
        $this->actingAs($user)->postJson('/account/email/confirm', ['code' => '123456'])->assertStatus(409);
        $this->actingAs($user)->withSession(['auth.otp_verified_at' => now()->timestamp])->from('/account/set-password')
            ->post('/account/set-password', ['password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertSessionHasErrors('account');

        $this->assertSame('Frozen Person', $user->fresh()->name);
        $this->assertNotNull($user->fresh()->passwordless_since);
    }

    public function test_password_reset_link_cannot_change_the_password(): void
    {
        [$user] = $this->frozenCustomer();
        $token = Password::broker()->createToken($user);

        $this->from('/password/reset/'.$token)->post('/password/reset', [
            'token' => $token, 'email' => $user->email, 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1',
        ])->assertSessionHasErrors('account');

        $this->assertTrue(Hash::check('old-password-1', $user->fresh()->password));
        $this->assertGuest();
    }

    public function test_closing_the_request_unfreezes_the_account(): void
    {
        [$user, $token, , $deletion] = $this->frozenCustomer();
        $admin = $this->staff();
        $flow = app(AccountDeletionWorkflow::class);
        $flow->reject($flow->startReview($deletion, $admin), $admin, 'customer_withdrew', 'Customer asked to keep the account.');

        $this->bearer($token)->patchJson('/api/v1/me', ['name' => 'Kept Account'])->assertOk();
        $this->assertSame('Kept Account', $user->fresh()->name);
    }
}
