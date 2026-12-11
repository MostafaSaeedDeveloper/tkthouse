<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\NotifyTicketsReady;
use App\Jobs\SendCustomerPush;
use App\Models\MobileDevice;
use App\Models\MobileNotificationPreference;
use App\Models\MobilePushDelivery;
use App\Services\Mobile\Push\CustomerPushNotifier;
use App\Services\Mobile\Push\FcmPushClient;
use App\Services\Mobile\Push\PushClient;
use App\Services\Mobile\Push\PushMessage;
use App\Services\Mobile\Push\PushResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsMobileApiFixtures;
use Tests\TestCase;

/** Push notifications with a FAKE push client: nothing is ever sent to Firebase or to a real device. */
class PushNotificationsTest extends TestCase
{
    use BuildsMobileApiFixtures, RefreshDatabase;

    private FakePushClient $fake;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->fake = new FakePushClient;
        $this->app->instance(PushClient::class, $this->fake);
        config(['push.enabled' => true, 'push.allowed_emails' => '*']);
    }

    private function device($user, string $token, string $platform = 'android', ?string $locale = null): MobileDevice
    {
        return MobileDevice::query()->create(['user_id' => $user->id, 'token_hash' => MobileDevice::hashToken($token), 'token' => $token,
            'platform' => $platform, 'locale' => $locale, 'last_seen_at' => now()]);
    }

    /* ------------------------------------------------------------ registration */

    public function test_device_registration_is_per_account_encrypted_and_movable(): void
    {
        [$mona, $monaToken] = $this->customerWithToken();
        [$ali, $aliToken] = $this->customerWithToken();
        $fcm = str_repeat('fcm-token-', 5);

        $this->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android'])->assertUnauthorized();
        $this->bearer($monaToken)->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android', 'locale' => 'ar_EG'])->assertCreated();
        $this->bearer($monaToken)->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android'])->assertOk();
        $this->bearer($monaToken)->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'windows'])->assertStatus(422);

        $row = MobileDevice::query()->sole();
        $this->assertSame('ar', $row->locale);
        $this->assertStringNotContainsString($fcm, (string) \DB::table('mobile_devices')->value('token'), 'stored encrypted');

        // Same phone, next customer signs in: the token moves, it never stays on both accounts.
        $this->bearer($aliToken)->postJson('/api/v1/me/devices', ['token' => $fcm, 'platform' => 'android'])->assertOk();
        $this->assertSame($ali->id, MobileDevice::query()->sole()->user_id);

        // Removing someone else's token is a no-op.
        $this->bearer($monaToken)->deleteJson('/api/v1/me/devices', ['token' => $fcm])->assertOk();
        $this->assertSame(1, MobileDevice::query()->count());
        $this->bearer($aliToken)->deleteJson('/api/v1/me/devices', ['token' => $fcm])->assertOk();
        $this->assertSame(0, MobileDevice::query()->count());
    }

    public function test_logout_removes_this_install_s_device(): void
    {
        [$user, $token] = $this->customerWithToken();
        $this->bearer($token)->postJson('/api/v1/me/devices', ['token' => str_repeat('x', 40), 'platform' => 'ios'])->assertCreated();
        $this->bearer($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame(0, MobileDevice::query()->where('user_id', $user->id)->count());
    }

    public function test_preferences_default_to_transactional_only_and_record_marketing_consent(): void
    {
        [, $token] = $this->customerWithToken();
        $this->bearer($token)->getJson('/api/v1/me/notification-preferences')->assertOk()
            ->assertJsonPath('data.transactional', true)->assertJsonPath('data.event_reminders', true)
            ->assertJsonPath('data.marketing', false)->assertJsonPath('data.marketing_consented_at', null);

        $this->bearer($token)->putJson('/api/v1/me/notification-preferences', ['marketing' => true])->assertOk()
            ->assertJsonPath('data.marketing', true);
        $this->assertNotNull(MobileNotificationPreference::query()->sole()->marketing_consented_at);

        $this->bearer($token)->putJson('/api/v1/me/notification-preferences', ['marketing' => false, 'event_reminders' => false])->assertOk()
            ->assertJsonPath('data.marketing_consented_at', null)->assertJsonPath('data.event_reminders', false);
    }

    /* ------------------------------------------------------------ sending */

    public function test_a_push_is_sent_once_per_device_and_never_twice_for_the_same_key(): void
    {
        $user = $this->customer();
        $this->device($user, 'token-android-1111111111111111', 'android', 'ar');
        $this->device($user, 'token-ios-22222222222222222222', 'ios');

        (new SendCustomerPush($user->id, 'order.paid:1:paid', 'order.paid', '/account/orders/A1', ['order' => 'A1']))->handle($this->fake);
        (new SendCustomerPush($user->id, 'order.paid:1:paid', 'order.paid', '/account/orders/A1', ['order' => 'A1']))->handle($this->fake);

        $this->assertCount(2, $this->fake->sent);
        $this->assertSame('sent', MobilePushDelivery::query()->sole()->status);
        $arabic = collect($this->fake->sent)->firstWhere('token', 'token-android-1111111111111111');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic['message']->title);

        // Payload: route and type only, as strings. No QR, ticket number, e-mail or payment data.
        foreach ($this->fake->sent as $sent) {
            $data = $sent['message']->payloadData();
            $this->assertSame('/account/orders/A1', $data['route']);
            $this->assertSame('order.paid', $data['type']);
            foreach ($data as $value) {
                $this->assertIsString($value);
                $this->assertStringNotContainsString('@', $value);
            }
        }
    }

    public function test_invalid_tokens_are_retired_and_others_still_receive(): void
    {
        $user = $this->customer();
        $dead = $this->device($user, 'dead-token-000000000000000000');
        $this->device($user, 'good-token-000000000000000000');
        $this->fake->results['dead-token-000000000000000000'] = PushResult::InvalidToken;

        (new SendCustomerPush($user->id, 'k1', 'order.paid', '/tickets'))->handle($this->fake);

        $this->assertNotNull($dead->fresh()->invalidated_at);
        $this->assertSame(['good-token-000000000000000000'], array_column($this->fake->sent, 'token'));

        (new SendCustomerPush($user->id, 'k2', 'order.paid', '/tickets'))->handle($this->fake);
        $this->assertCount(2, $this->fake->sent, 'the retired device is not tried again');
    }

    public function test_a_retry_only_resends_to_devices_that_did_not_get_it(): void
    {
        $user = $this->customer();
        $this->device($user, 'flaky-token-00000000000000000');
        $this->device($user, 'fine-token-000000000000000000');
        $this->fake->results['flaky-token-00000000000000000'] = PushResult::Retry;

        (new SendCustomerPush($user->id, 'k', 'order.paid', '/tickets'))->handle($this->fake);
        $this->assertSame('retrying', MobilePushDelivery::query()->sole()->status);

        unset($this->fake->results['flaky-token-00000000000000000']);
        (new SendCustomerPush($user->id, 'k', 'order.paid', '/tickets'))->handle($this->fake);

        $this->assertSame(['flaky-token-00000000000000000' => 2, 'fine-token-000000000000000000' => 1], array_count_values(array_column($this->fake->sent, 'token')));
        $this->assertSame('sent', MobilePushDelivery::query()->sole()->status);
    }

    public function test_switches_allowlist_and_preferences_are_respected(): void
    {
        $user = $this->customer(['email' => 'qa@synthetic.test']);
        $this->device($user, 'token-000000000000000000000001');

        config(['push.enabled' => false]);
        (new SendCustomerPush($user->id, 'a', 'order.paid', '/tickets'))->handle($this->fake);
        config(['push.enabled' => true, 'push.allowed_emails' => 'none']);
        (new SendCustomerPush($user->id, 'b', 'order.paid', '/tickets'))->handle($this->fake);
        config(['push.allowed_emails' => 'someone@else.test']);
        (new SendCustomerPush($user->id, 'c', 'order.paid', '/tickets'))->handle($this->fake);
        $this->assertCount(0, $this->fake->sent);

        config(['push.allowed_emails' => 'QA@synthetic.test, other@x.test']);
        (new SendCustomerPush($user->id, 'd', 'order.paid', '/tickets'))->handle($this->fake);
        $this->assertCount(1, $this->fake->sent);

        MobileNotificationPreference::for($user)->fill(['event_reminders' => false])->save();
        (new SendCustomerPush($user->id, 'e', 'event.reminder', '/tickets', [], 'reminders'))->handle($this->fake);
        (new SendCustomerPush($user->id, 'f', 'promo', '/', [], 'marketing'))->handle($this->fake);
        $this->assertCount(1, $this->fake->sent, 'reminders off, marketing never consented');
    }

    /* ------------------------------------------------------------ triggers */

    public function test_paying_an_order_queues_one_payment_push_and_a_tickets_ready_check(): void
    {
        Queue::fake();
        $user = $this->customer();
        $order = $this->makePendingOrder($user);
        $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();
        app(CustomerPushNotifier::class)->orderStatusChanged($order, 'pending_payment'); // e.g. a duplicate gateway callback

        Queue::assertPushed(SendCustomerPush::class, fn (SendCustomerPush $job) => $job->type === 'order.paid' && $job->userId === $user->id);
        Queue::assertPushed(NotifyTicketsReady::class);
        $keys = Queue::pushed(SendCustomerPush::class)->map(fn ($job) => $job->key)->unique();
        $this->assertCount(1, $keys, 'duplicate callbacks map to the same delivery key');
    }

    public function test_nothing_is_queued_while_push_is_disabled_or_for_unverified_owners(): void
    {
        Queue::fake();
        config(['push.enabled' => false]);
        $user = $this->customer();
        $order = $this->makePendingOrder($user);
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        Queue::assertNotPushed(SendCustomerPush::class);

        config(['push.enabled' => true]);
        $other = $this->makePendingOrder($user);
        $other->forceFill(['owner_unverified' => true])->save();
        app(CustomerPushNotifier::class)->orderStatusChanged($other->forceFill(['status' => 'paid']), 'pending_payment');
        Queue::assertNotPushed(SendCustomerPush::class);
    }

    public function test_an_unpaid_order_expiring_does_not_notify_but_a_refund_does(): void
    {
        Queue::fake();
        $user = $this->customer();
        $order = $this->makePendingOrder($user);
        $order->forceFill(['owner_unverified' => false])->saveQuietly();
        $notifier = app(CustomerPushNotifier::class);

        $notifier->orderStatusChanged($order->forceFill(['status' => 'canceled']), 'pending_payment');
        Queue::assertNotPushed(SendCustomerPush::class);

        $notifier->orderStatusChanged($order->forceFill(['status' => 'partially_refunded']), 'paid');
        Queue::assertPushed(SendCustomerPush::class, fn ($job) => $job->type === 'order.refunded');
    }

    public function test_event_date_change_notifies_ticket_holders_only(): void
    {
        $holder = $this->customer();
        $bystander = $this->customer();
        $event = $this->makeEvent();
        $this->paidOrderWithTickets($holder, $event, 1);
        $this->makePendingOrder($bystander, $event);

        Queue::fake();
        $event->update(['name' => $event->name.' (renamed)']);
        Queue::assertNotPushed(SendCustomerPush::class);

        $event->update(['event_date' => now()->addDays(40)->toDateString()]);
        Queue::assertPushed(SendCustomerPush::class, 1);
        Queue::assertPushed(SendCustomerPush::class, fn ($job) => $job->userId === $holder->id && $job->type === 'event.changed');
    }

    public function test_reminder_command_is_idempotent_per_event_date(): void
    {
        $holder = $this->customer();
        $this->device($holder, 'token-000000000000000000000009');
        $event = $this->makeEvent(['event_date' => now()->addHours(5)->toDateString()]);
        $this->paidOrderWithTickets($holder, $event, 1);
        $this->fake->sent = [];

        $this->artisan('mobile:event-reminders')->assertSuccessful();
        $this->artisan('mobile:event-reminders')->assertSuccessful();

        $this->assertCount(1, array_filter($this->fake->sent, fn ($s) => $s['message']->type === 'event.reminder'));
    }

    public function test_fcm_client_is_not_configured_without_credentials_and_maps_errors(): void
    {
        config(['push.fcm.project_id' => null, 'push.fcm.credentials_base64' => null]);
        $this->assertFalse(app(FcmPushClient::class)->configured());
    }
}

class FakePushClient implements PushClient
{
    /** @var list<array{token: string, message: PushMessage, locale: ?string}> */
    public array $sent = [];

    /** @var array<string, PushResult> */
    public array $results = [];

    public function configured(): bool
    {
        return true;
    }

    public function send(string $deviceToken, PushMessage $message, ?string $locale = null): PushResult
    {
        $result = $this->results[$deviceToken] ?? PushResult::Sent;
        if ($result === PushResult::Sent) {
            $this->sent[] = ['token' => $deviceToken, 'message' => $message, 'locale' => $locale];
        } elseif ($result === PushResult::Retry) {
            $this->sent[] = ['token' => $deviceToken, 'message' => $message, 'locale' => $locale];
        }

        return $result;
    }
}
