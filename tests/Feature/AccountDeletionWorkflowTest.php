<?php

namespace Tests\Feature;

use App\Enums\AccountDeletionStatus;
use App\Jobs\SendCustomerPush;
use App\Mail\AccountDeletionMail;
use App\Models\AccountDeletionRequest;
use App\Models\Customer;
use App\Models\MobileDevice;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Account\AccountDeletionProcessor;
use App\Services\Account\AccountDeletionService;
use App\Services\Account\AccountDeletionWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/**
 * Account deletion, end to end: the customer's verified request (app or website), the admin review workflow, the actual
 * erasure / anonymisation with financial records kept, e-mails, admin alerts, audit trail and the security rules.
 * Synthetic data in the in-memory test database only.
 */
class AccountDeletionWorkflowTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['session.driver' => 'array']);
    }

    // ── fixtures ───────────────────────────────────────────────────────────────────────────────────────────────

    private function staff(array $permissions = ['account-deletions.view', 'account-deletions.process'], string $name = 'Reviewer'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** A customer with a past paid order (tickets used), payment data mentioning their details, and an app session. */
    private function customerWithHistory(bool $upcoming = false): array
    {
        [$user, $token] = $this->customerWithToken(['name' => 'Salma Fathy', 'email' => 'salma@example.test', 'phone' => '+201011112222', 'password' => 'password']);
        $event = $this->makeEvent(['event_date' => $upcoming ? now()->addDays(5)->toDateString() : now()->subDays(20)->toDateString()]);
        $order = $this->paidOrderWithTickets($user, $event, people: 1);
        Customer::query()->whereKey($order->customer_id)->update(['first_name' => 'Salma', 'last_name' => 'Fathy', 'email' => 'salma@example.test', 'phone' => '+201011112222', 'address' => '12 Nile St']);
        DB::table('order_items')->where('order_id', $order->id)->update(['holder_name' => 'Salma Fathy', 'holder_email' => 'salma@example.test', 'holder_phone' => '+201011112222']);
        DB::table('issued_tickets')->where('order_id', $order->id)->update(['holder_name' => 'Salma Fathy', 'holder_email' => 'salma@example.test']);
        $attempt = PaymentAttempt::create([
            'order_id' => $order->id, 'provider' => 'fake', 'method_code' => 'fake_card', 'amount' => 100, 'currency' => 'EGP', 'status' => 'succeeded',
            'internal_reference' => PaymentAttempt::newInternalReference(), 'transaction_id' => 'TXN-KEEP-1',
            'meta' => ['customer' => ['name' => 'Salma Fathy', 'email' => 'salma@example.test', 'phone' => '01011112222'], 'gateway_ref' => 'G-1'],
        ]);
        MobileDevice::query()->create(['user_id' => $user->id, 'token_hash' => MobileDevice::hashToken(str_repeat('c', 40)), 'token' => str_repeat('c', 40), 'platform' => 'android']);

        return [$user, $token, $order, $attempt];
    }

    private function requested(User $user, string $source = 'app', ?string $platform = 'android'): AccountDeletionRequest
    {
        return app(AccountDeletionService::class)->request($user, $source, 'moving away', $platform, 'en')[0];
    }

    private function inReview(AccountDeletionRequest $request, User $admin): AccountDeletionRequest
    {
        return app(AccountDeletionWorkflow::class)->startReview($request, $admin);
    }

    private function sentKinds(): array
    {
        $kinds = [];
        Mail::assertQueued(AccountDeletionMail::class, function (AccountDeletionMail $m) use (&$kinds) {
            $kinds[] = $m->kind;

            return true;
        });

        return $kinds;
    }

    // ── customer request ───────────────────────────────────────────────────────────────────────────────────────

    public function test_app_request_is_recorded_once_emails_once_alerts_staff_once_and_signs_out_everywhere(): void
    {
        $admin = $this->staff();
        [$user, $token] = $this->customerWithHistory();
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'remember-me-1']);

        $this->bearer($token)->postJson('/api/v1/me/deletion-request', ['confirm' => true, 'platform' => 'ios', 'locale' => 'ar'])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.open', true)
            ->assertJsonPath('data.reference', 'DEL-'.str_pad((string) AccountDeletionRequest::query()->value('id'), 6, '0', STR_PAD_LEFT));

        $request = AccountDeletionRequest::query()->sole();
        $this->assertSame(['app', 'ios', 'app_session', 'ar'], [$request->source, $request->platform, $request->verification, $request->locale]);
        $this->assertSame(AccountDeletionRequest::hashEmail('SALMA@example.test'), $request->email_hash);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame('remember-me-1', DB::table('users')->where('id', $user->id)->value('remember_token'));
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();

        Mail::assertQueued(AccountDeletionMail::class, fn (AccountDeletionMail $m) => $m->kind === 'received' && $m->hasTo('salma@example.test') && $m->locale === 'ar');
        $this->assertSame(1, $admin->notifications()->where('data->type', 'account_deletion.requested')->count());

        // Repeating it (another device, double tap): same request, no new e-mail or alert.
        $token2 = app(\App\Services\Mobile\MobileTokenIssuer::class)->issue($user, 'Tablet')['token'];
        $this->bearer($token2)->postJson('/api/v1/me/deletion-request', ['confirm' => true])->assertOk()->assertJsonPath('data.id', $request->id);
        $this->assertSame(1, AccountDeletionRequest::query()->count());
        $this->assertSame(['received'], $this->sentKinds());
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertTrue($request->events()->where('action', 'resubmitted')->exists());
    }

    public function test_status_endpoint_shows_only_the_callers_own_request(): void
    {
        [$user, $token] = $this->customerWithToken();
        [$other, $otherToken] = $this->customerWithToken();
        $this->bearer($token)->getJson('/api/v1/me/deletion-request')->assertOk()->assertJsonPath('data', null);

        $this->requested($other);
        $this->bearer($token)->getJson('/api/v1/me/deletion-request')->assertOk()->assertJsonPath('data', null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me/deletion-request')->assertUnauthorized();
    }

    public function test_sign_in_details_are_frozen_while_a_request_is_open(): void
    {
        [$user] = $this->customerWithToken(['passwordless_since' => now()]);
        $this->requested($user);
        $token = app(\App\Services\Mobile\MobileTokenIssuer::class)->issue($user->fresh(), 'Phone again')['token'];

        $this->bearer($token)->postJson('/api/v1/me/email', ['email' => 'new@example.test'])->assertStatus(409)->assertJsonPath('code', 'deletion_pending');
        $this->bearer($token)->postJson('/api/v1/me/password', ['password' => 'NewPassword1', 'password_confirmation' => 'NewPassword1'])->assertStatus(409);
        // Still able to see their tickets while the request is open.
        $this->bearer($token)->getJson('/api/v1/me')->assertOk();
    }

    public function test_push_stops_while_a_request_is_open(): void
    {
        config(['push.enabled' => true, 'push.allowed_emails' => '*']);
        [$user] = $this->customerWithToken();
        $this->assertTrue(SendCustomerPush::mayNotify($user, 'transactional'));
        $this->requested($user);
        $this->assertFalse(SendCustomerPush::mayNotify($user->fresh(), 'transactional'));
    }

    // ── admin access ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_staff_with_the_permissions_can_see_or_act(): void
    {
        [$customer] = $this->customerWithToken();
        $request = $this->requested($customer);
        $viewer = $this->staff(['account-deletions.view']);
        $other = $this->staff(['orders.view', 'dashboard.view']);

        $this->get(route('admin.account-deletions.index'))->assertRedirect();
        $this->actingAs($customer)->get(route('admin.account-deletions.index'))->assertForbidden();
        $this->actingAs($other)->get(route('admin.account-deletions.index'))->assertForbidden();
        $this->actingAs($other)->get(route('admin.account-deletions.show', $request))->assertForbidden();

        $this->actingAs($viewer)->get(route('admin.account-deletions.index'))->assertOk()->assertSee($request->reference());
        $this->actingAs($viewer)->get(route('admin.account-deletions.show', $request))->assertOk()->assertDontSee('Start review');
        $this->actingAs($viewer)->post(route('admin.account-deletions.start', $request))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])->assertForbidden();
        $this->assertSame(AccountDeletionStatus::Pending, $request->fresh()->status);
    }

    public function test_admin_actions_are_csrf_protected_post_routes(): void
    {
        foreach (['start', 'take-over', 'note', 'hold', 'clear-hold', 'reject', 'complete'] as $action) {
            $route = Route::getRoutes()->getByName('admin.account-deletions.'.$action);
            $this->assertSame(['POST'], $route->methods(), $action);
            $this->assertContains('web', $route->gatherMiddleware(), $action); // web group = VerifyCsrfToken
            $this->assertContains('permission:account-deletions.process', $route->gatherMiddleware(), $action);
        }
    }

    public function test_list_filters_search_and_detail_page(): void
    {
        $admin = $this->staff();
        [$a] = $this->customerWithToken(['name' => 'Alpha Web', 'email' => 'alpha@example.test']);
        [$b] = $this->customerWithToken(['name' => 'Beta App', 'email' => 'beta@example.test']);
        $web = $this->requested($a, 'web', null);
        $app = $this->requested($b, 'app', 'ios');
        AccountDeletionRequest::query()->whereKey($app->id)->update(['created_at' => now()->subDays(40)]);

        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['source' => 'web']))->assertOk()->assertSee('alpha@example.test')->assertDontSee('beta@example.test');
        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['source' => 'ios']))->assertSee('beta@example.test')->assertDontSee('alpha@example.test');
        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['search' => $web->reference()]))->assertSee('alpha@example.test')->assertDontSee('beta@example.test');
        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['overdue' => 1]))->assertSee('beta@example.test')->assertDontSee('alpha@example.test');
        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['sort' => 'status', 'dir' => 'asc']))->assertOk();
        $this->actingAs($admin)->get(route('admin.account-deletions.index', ['sort' => 'password']))->assertSessionHasErrors('sort');

        $this->actingAs($admin)->get(route('admin.account-deletions.show', $app))->assertOk()
            ->assertSee('Start review')->assertSee('iOS app')->assertSee('Overdue')->assertSee('What happens to the data')
            ->assertDontSee((string) $b->password);
    }

    // ── workflow ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_the_reviewer_can_decide_and_take_over_is_explicit_and_audited(): void
    {
        $first = $this->staff(name: 'First');
        $second = $this->staff(name: 'Second');
        [$customer] = $this->customerWithHistory();
        $request = $this->requested($customer);

        $this->actingAs($first)->post(route('admin.account-deletions.start', $request))->assertRedirect();
        $this->assertSame([AccountDeletionStatus::InReview, $first->id], [$request->fresh()->status, $request->fresh()->reviewer_id]);

        // Second admin (another tab, at the same time) cannot start, complete or reject it.
        $this->actingAs($second)->post(route('admin.account-deletions.start', $request))->assertSessionHasErrors('status');
        $this->actingAs($second)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])->assertSessionHasErrors('status');
        $this->actingAs($second)->post(route('admin.account-deletions.reject', $request), ['decision_code' => 'duplicate', 'decision_note' => 'Duplicate of another request we already handled.'])->assertSessionHasErrors('status');
        $this->assertSame(AccountDeletionStatus::InReview, $request->fresh()->status);

        $this->actingAs($second)->post(route('admin.account-deletions.take-over', $request), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($second)->post(route('admin.account-deletions.take-over', $request), ['note' => 'First is on leave'])->assertRedirect();
        $this->assertSame($second->id, $request->fresh()->reviewer_id);
        $this->actingAs($first)->post(route('admin.account-deletions.note', $request), ['note' => 'Handed over'])->assertRedirect();

        $actions = $request->events()->pluck('action')->all();
        $this->assertSame(['submitted', 'customer_emailed', 'review_started', 'taken_over', 'note'], $actions);
        $this->assertSame($first->id, $request->events()->where('action', 'review_started')->value('actor_id'));
        $this->assertTrue(DB::table('activity_log')->where('log_name', 'account_deletion')->where('causer_id', $second->id)->exists());
    }

    public function test_upcoming_tickets_block_completion_and_the_request_is_put_on_hold_with_an_email(): void
    {
        $admin = $this->staff();
        [$customer, , $order] = $this->customerWithHistory(upcoming: true);
        $request = $this->inReview($this->requested($customer), $admin);

        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])
            ->assertSessionHasErrors('confirmation');
        $this->assertSame(AccountDeletionStatus::InReview, $request->fresh()->status);
        $this->assertSame('salma@example.test', $customer->fresh()->email, 'nothing was erased');
        $this->assertSame(1, DB::table('tickets')->where('order_id', $order->id)->where('status', '!=', 'canceled')->count(), 'tickets stay valid');

        $this->actingAs($admin)->get(route('admin.account-deletions.show', $request))->assertSee('This account cannot be deleted yet');
        $this->actingAs($admin)->post(route('admin.account-deletions.hold', $request), [
            'hold_reason' => 'You have a ticket for an event next week. We will delete your account after the event.',
            'follow_up_at' => now()->addDays(6)->toDateString(),
        ])->assertRedirect();
        $fresh = $request->fresh();
        $this->assertTrue($fresh->isOnHold());
        $this->assertSame(AccountDeletionStatus::InReview, $fresh->status);
        Mail::assertQueued(AccountDeletionMail::class, fn (AccountDeletionMail $m) => $m->kind === 'on_hold' && str_contains((string) $m->explanation, 'next week'));
        $this->assertNotContains('completed', $this->sentKinds());
    }

    public function test_completion_erases_personal_data_keeps_financial_records_and_emails_after_commit(): void
    {
        $admin = $this->staff();
        [$customer, $token, $order, $attempt] = $this->customerWithHistory();
        $request = $this->inReview($this->requested($customer), $admin);
        $orderTotal = (string) $order->total_amount;

        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => 'del-wrong', 'acknowledge' => 1])->assertSessionHasErrors('confirmation');
        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference()])->assertSessionHasErrors('acknowledge');
        $this->assertSame('salma@example.test', $customer->fresh()->email);

        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => strtolower($request->reference()), 'acknowledge' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();

        // Account: anonymised and unusable.
        $u = DB::table('users')->where('id', $customer->id)->first();
        $this->assertSame('Deleted customer', $u->name);
        $this->assertStringEndsWith('@'.AccountDeletionProcessor::DELETED_DOMAIN, $u->email);
        $this->assertNull($u->phone);
        $this->assertFalse((bool) $u->is_active);
        $this->assertFalse(Auth::attempt(['email' => 'salma@example.test', 'password' => 'password']));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $customer->id)->count());
        $this->assertSame(0, DB::table('mobile_devices')->where('user_id', $customer->id)->count());
        Auth::forgetGuards();
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();

        // Financial records: kept, with amounts and references, without the personal data.
        $keptOrder = Order::withTrashed()->find($order->id);
        $this->assertNotNull($keptOrder);
        $this->assertSame($orderTotal, (string) $keptOrder->total_amount);
        $this->assertSame('paid', $keptOrder->status);
        $keptAttempt = PaymentAttempt::query()->find($attempt->id);
        $this->assertSame('TXN-KEEP-1', $keptAttempt->transaction_id);
        $this->assertSame('G-1', $keptAttempt->meta['gateway_ref']);
        $this->assertStringNotContainsString('salma', mb_strtolower(json_encode($keptAttempt->meta)));
        $this->assertStringNotContainsString('1011112222', json_encode($keptAttempt->meta));

        $c = DB::table('customers')->where('id', $order->customer_id)->first();
        $this->assertSame([null, null], [$c->phone, $c->address]);
        $this->assertStringEndsWith('@'.AccountDeletionProcessor::DELETED_DOMAIN, $c->email);
        $this->assertSame(0, DB::table('order_items')->where('holder_email', 'salma@example.test')->count());
        $this->assertSame(0, DB::table('issued_tickets')->where('holder_email', 'salma@example.test')->count());

        // Request: completed, minimised, audited; e-mail queued to the ORIGINAL address once processing succeeded.
        $fresh = $request->fresh();
        $this->assertSame(AccountDeletionStatus::Completed, $fresh->status);
        $this->assertSame($admin->id, $fresh->decided_by);
        $this->assertSame('s•••@example.test', $fresh->email);
        $this->assertSame(1, (int) $fresh->result['orders_retained']);
        $this->assertArrayNotHasKey('profile_image', $fresh->result);
        $this->assertNotNull($fresh->customer_notified_at);
        Mail::assertQueued(AccountDeletionMail::class, fn (AccountDeletionMail $m) => $m->kind === 'completed' && $m->hasTo('salma@example.test'));
        $this->assertTrue($fresh->events()->where('action', 'completed')->where('actor_id', $admin->id)->exists());

        // Repeating it (double submit / second tab) changes nothing and sends nothing more.
        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, collect($this->sentKinds())->filter(fn ($k) => $k === 'completed')->count());
        $this->assertSame(1, $fresh->events()->where('action', 'completed')->count());

        // The admin pages no longer show the personal data.
        $this->actingAs($admin)->get(route('admin.account-deletions.show', $request))->assertOk()->assertDontSee('Salma Fathy')->assertDontSee('salma@example.test');
        $this->actingAs($admin)->get(route('admin.account-deletions.index'))->assertDontSee('salma@example.test');

        // A new account with the same address is a new customer and can ask again later.
        $again = User::factory()->create(['email' => 'salma@example.test']);
        $this->assertSame(2, $this->requested($again)->id);
    }

    public function test_a_failure_during_processing_rolls_everything_back(): void
    {
        $admin = $this->staff();
        [$customer, , $order] = $this->customerWithHistory();
        $request = $this->inReview($this->requested($customer), $admin);
        Mail::fake(); // forget the "received" e-mail

        $this->app->bind(AccountDeletionProcessor::class, fn () => new class extends AccountDeletionProcessor {
            public function process(AccountDeletionRequest $request, array $scope): array
            {
                parent::process($request, $scope); // erase first…

                throw new RuntimeException('disk full'); // …then fail: everything must roll back
            }
        });

        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])
            ->assertSessionHasErrors('confirmation');

        $this->assertSame('salma@example.test', DB::table('users')->where('id', $customer->id)->value('email'));
        $this->assertSame('Salma', DB::table('customers')->where('id', $order->customer_id)->value('first_name'));
        $this->assertSame(AccountDeletionStatus::InReview, $request->fresh()->status);
        $this->assertSame('salma@example.test', $request->fresh()->email);
        $this->assertTrue($request->events()->where('action', 'completion_failed')->exists());
        Mail::assertNothingQueued();
    }

    public function test_rejection_needs_a_documented_reason_and_explanation_and_allows_a_new_request(): void
    {
        $admin = $this->staff();
        [$customer] = $this->customerWithHistory();
        $request = $this->inReview($this->requested($customer), $admin);

        $this->actingAs($admin)->post(route('admin.account-deletions.reject', $request), ['decision_code' => 'we_feel_like_it', 'decision_note' => str_repeat('x', 30)])->assertSessionHasErrors('decision_code');
        $this->actingAs($admin)->post(route('admin.account-deletions.reject', $request), ['decision_code' => 'legal_hold', 'decision_note' => 'short'])->assertSessionHasErrors('decision_note');
        $this->assertSame(AccountDeletionStatus::InReview, $request->fresh()->status);

        $this->actingAs($admin)->post(route('admin.account-deletions.reject', $request), [
            'decision_code' => 'legal_hold', 'decision_note' => 'A payment dispute on one of your orders is still open with the bank.',
        ])->assertRedirect();
        $fresh = $request->fresh();
        $this->assertSame([AccountDeletionStatus::Rejected, 'legal_hold', $admin->id], [$fresh->status, $fresh->decision_code, $fresh->decided_by]);
        Mail::assertQueued(AccountDeletionMail::class, fn (AccountDeletionMail $m) => $m->kind === 'rejected' && str_contains((string) $m->explanation, 'dispute'));
        $this->assertSame('salma@example.test', $customer->fresh()->email, 'nothing erased on rejection');

        // Closed requests can't be changed; the customer can simply ask again.
        $this->actingAs($admin)->post(route('admin.account-deletions.complete', $request), ['confirmation' => $request->reference(), 'acknowledge' => 1])->assertSessionHasErrors('status');
        $new = $this->requested($customer->fresh());
        $this->assertNotSame($request->id, $new->id);
        $this->assertSame(AccountDeletionStatus::Pending, $new->status);
    }

    public function test_concurrent_completion_runs_once(): void
    {
        $admin = $this->staff();
        [$customer] = $this->customerWithHistory();
        $request = $this->inReview($this->requested($customer), $admin);
        $workflow = app(AccountDeletionWorkflow::class);
        $stale = $request->fresh(); // a second tab loaded before the first completed

        $workflow->complete($request, $admin, $request->reference());
        $workflow->complete($stale, $admin, $stale->reference());

        $this->assertSame(1, $request->events()->where('action', 'completed')->count());
        $this->assertSame(1, collect($this->sentKinds())->filter(fn ($k) => $k === 'completed')->count());
    }

    public function test_holder_details_on_other_peoples_orders_are_anonymised_without_touching_the_buyer(): void
    {
        $admin = $this->staff();
        [$customer] = $this->customerWithToken(['email' => 'guest@example.test']);
        [$friend] = $this->customerWithToken(['email' => 'friend@example.test']);
        $order = $this->paidOrderWithTickets($friend, $this->makeEvent(['event_date' => now()->subDays(30)->toDateString()]), people: 2);
        DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->limit(1)->update(['holder_name' => 'Guest Person', 'holder_email' => 'guest@example.test']);
        DB::table('issued_tickets')->where('order_id', $order->id)->orderBy('id')->limit(1)->update(['holder_name' => 'Guest Person', 'holder_email' => 'guest@example.test']);

        $request = $this->inReview($this->requested($customer), $admin);
        app(AccountDeletionWorkflow::class)->complete($request, $admin, $request->reference());

        $this->assertSame(0, DB::table('order_items')->where('holder_email', 'guest@example.test')->count());
        $this->assertSame(1, DB::table('order_items')->where('order_id', $order->id)->where('holder_email', 'holder2@example.test')->count(), 'other holders untouched');
        $this->assertSame($friend->id, Order::query()->find($order->id)->user_id);
        $this->assertSame('friend@example.test', $friend->fresh()->email);
    }

    // ── reminders ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_overdue_requests_raise_one_reminder_a_day(): void
    {
        config(['account_deletion.handling_days' => 30]);
        $admin = $this->staff();
        [$a] = $this->customerWithToken();
        [$b] = $this->customerWithToken();
        $old = $this->requested($a);
        $this->requested($b);
        AccountDeletionRequest::query()->whereKey($old->id)->update(['created_at' => now()->subDays(31)]);

        $this->artisan('account-deletions:remind')->assertSuccessful();
        $this->artisan('account-deletions:remind')->assertSuccessful();

        $this->assertSame(1, $admin->notifications()->where('data->type', 'account_deletion.overdue')->count());
        $this->assertSame(1, $old->events()->where('action', 'reminder_sent')->count());
        $this->assertNotNull($old->fresh()->last_reminded_at);
    }
}
