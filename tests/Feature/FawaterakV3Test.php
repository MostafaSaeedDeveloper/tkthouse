<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminPanelAccess;
use App\Mail\HolderTicketsIssuedMail;
use App\Mail\OrderTicketsIssuedMail;
use App\Models\IntegrationAccount;
use App\Models\IssuedTicket;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentMethod;
use App\Models\PaymentRefund;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Payments\PaymentService;
use App\Services\Payments\Refunds\RefundService;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Tests\Support\BuildsMerchantAccounts;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/**
 * Fawaterk API v3 against a MOCK of the documented contract (tests/Support/BuildsMerchantAccounts.php). Nothing here contacts Fawaterk:
 * these tests prove OUR behaviour (verification, idempotency, version binding), not that Fawaterk's sandbox behaves as documented.
 * Real-sandbox verification is a separate, manual step (docs/fawaterak-v3-migration.md).
 */
class FawaterakV3Test extends TestCase
{
    use BuildsMerchantAccounts, BuildsOrders, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->fakeProviders();
        config(['payments.fawaterak.verified' => true, 'payments.refunds.live_api_enabled' => true, 'payments.fawaterak.v3.refund_approval_completes' => false]);
        $this->customer = User::factory()->create();
        $this->makeMethod('fawaterak', 'fawaterak_card', ['api_key' => 'L', 'provider_key' => '2']);
        $this->makeMethod('fawaterak', 'fawaterak_wallet', ['api_key' => 'L', 'provider_key' => '4']);
        $this->makeMethod('fawaterak', 'fawaterak_apple_pay', ['api_key' => 'L', 'provider_key' => '99']);
        SystemSettings::set('refund_approval_required', false);
    }

    // ------------------------------------------------------------------ helpers

    private function open(IntegrationAccount $acc, string $method = 'fawaterak_card', float $unit = 150): PaymentAttempt
    {
        $order = $this->makePendingOrder($this->customer, null, 2, $unit, $method);
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        $url = app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', $method)->first());
        $this->assertStringStartsWith('https://', $url);

        return $order->paymentAttempts()->latest('id')->firstOrFail();
    }

    private function hook(array $payload)
    {
        return $this->postJson(route('front.fawaterak.webhook'), $payload);
    }

    private function createCall(): array
    {
        return collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'));
    }

    private function tickets(PaymentAttempt $a): int
    {
        return IssuedTicket::where('order_id', $a->order_id)->count();
    }

    private function allCalls(string $needle): int
    {
        return collect($this->httpLog)->filter(fn ($l) => str_contains($l['url'], $needle))->count();
    }

    // ------------------------------------------------------------------ 1-5 initialization, hosted checkout, card / wallet / Apple Pay

    public function test_initialization_creates_a_v3_attempt_bound_to_the_intent_key_and_sends_the_documented_request(): void
    {
        $acc = $this->v3Account();
        $a = $this->open($acc);

        $this->assertSame('v3', $a->api_version);
        $this->assertSame('v3', $a->fawaterakApiVersion());
        $this->assertTrue(array_key_exists($a->transaction_id, $this->fawV3), 'the intent_key is the attempt transaction id');
        $this->assertNull($a->provider_order_id, 'no numeric transaction exists before payment');

        $call = $this->createCall();
        $this->assertSame('Bearer v3tok-cid-V3', $call['bearer']);
        $this->assertStringStartsWith('https://staging.fawaterk.com/api/v3/createTransaction', $call['url']);
        $body = $call['data'];
        $this->assertSame(300.0, (float) $body['cartTotal']);
        $this->assertSame('EGP', $body['currency']);
        $this->assertSame(2, $body['payment_method_id']);
        $this->assertTrue($body['redirectOption']);
        $this->assertSame($a->internal_reference, $body['pay_load']['attempt']);
        $this->assertSame($a->internal_reference, $body['tr_number']);
        $this->assertSame(route('front.fawaterak.webhook'), $body['redirectionUrls']['webhookUrl']);
        $this->assertStringContainsString('/payments/fawaterak/callback/', $body['redirectionUrls']['successUrl']);
        $this->assertArrayNotHasKey('api_key', $body);
        $this->assertStringNotContainsString('csecret', json_encode($body));
    }

    public function test_without_a_method_id_the_customer_gets_the_hosted_checkout_url(): void
    {
        $acc = $this->v3Account('H', ['v3_provider_card' => '']);
        $a = $this->open($acc);

        $this->assertArrayNotHasKey('payment_method_id', $this->createCall()['data']);
        $this->assertArrayNotHasKey('redirectOption', $this->createCall()['data']);
        $this->assertStringStartsWith('https://app.fawaterk.com/ts/', data_get($a->meta, 'url'));
    }

    public function test_card_and_wallet_use_their_own_v3_method_ids_and_an_unlisted_id_falls_back_to_hosted_checkout(): void
    {
        $acc = $this->v3Account('M', ['supported_methods' => 'fawaterak_card,fawaterak_wallet,fawaterak_apple_pay', 'v3_provider_wallet' => '4', 'v3_provider_apple_pay' => '99']);

        $this->open($acc, 'fawaterak_card');
        $this->assertSame(2, $this->createCall()['data']['payment_method_id']);

        $this->open($acc, 'fawaterak_wallet');
        $this->assertSame(4, $this->createCall()['data']['payment_method_id']);

        // Apple Pay is not in the documented v3 reference; id 99 is not in this merchant's getTrPaymentmethods list, so it is NOT sent:
        // the checkout still works through the hosted page instead of failing on a stale v2 identifier.
        $a = $this->open($acc, 'fawaterak_apple_pay');
        $this->assertArrayNotHasKey('payment_method_id', $this->createCall()['data']);
        $this->assertStringStartsWith('https://app.fawaterk.com/ts/', data_get($a->meta, 'url'));

        // ... and once Fawaterk lists it for the merchant, the id is used.
        Cache::flush();
        $this->fawV3EnabledMethods = [2, 4, 99];
        $this->open($acc, 'fawaterak_apple_pay');
        $this->assertSame(99, $this->createCall()['data']['payment_method_id']);
    }

    // ------------------------------------------------------------------ 6 confirmation, 20-21 tickets

    public function test_a_signed_paid_webhook_triggers_server_verification_and_issues_each_ticket_once(): void
    {
        $acc = $this->v3Account();
        $a = $this->open($acc);
        $tx = $this->fawV3Pays($a);

        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-V3'))->assertOk()->assertJson(['authenticated' => true, 'outcome' => 'paid']);

        $a->refresh();
        $this->assertSame('paid', $a->status);
        $this->assertSame((string) $tx, $a->provider_order_id, 'numeric transaction id kept for refunds');
        $this->assertSame('paid', $a->order->fresh()->status);
        $this->assertSame(2, $this->tickets($a));
        Mail::assertSent(OrderTicketsIssuedMail::class, 1);
        Mail::assertSent(HolderTicketsIssuedMail::class, 2);
        $this->assertSame('valid', WebhookEvent::query()->latest('id')->value('signature_status'));
    }

    public function test_exactly_one_documented_key_signs_v3_webhooks_and_alternatives_are_refused(): void
    {
        // Dedicated v3 key set: only it is accepted; the API key and the v2 vendor key are refused.
        $acc = $this->v3Account('K', [], ['vendor_key' => 'OLDV2']);
        $a = $this->open($acc);
        $tx = $this->fawV3Pays($a);
        foreach (['APIKEY-K', 'OLDV2', 'csecret-K'] as $wrong) {
            $this->hook($this->fawV3Webhook($a, $tx, $wrong))->assertStatus(403);
        }
        $this->assertSame('initiated', $a->fresh()->status);
        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-K'))->assertOk()->assertJson(['authenticated' => true]);
        $this->assertSame('paid', $a->fresh()->status);

        // No dedicated key: the stored API key (the spec's "vendor API key") is the one key.
        $acc2 = $this->account('fawaterak', 'K2', ['api_version' => 'v3', 'client_id' => 'cid-K2', 'api_url' => 'https://staging.fawaterk.com', 'supported_methods' => 'fawaterak_card'], ['client_secret' => 'csecret-K2', 'api_key' => 'APIKEY-K2', 'vendor_key' => 'OLDV2']);
        $b = $this->open($acc2);
        $tx2 = $this->fawV3Pays($b);
        $this->hook($this->fawV3Webhook($b, $tx2, 'OLDV2'))->assertStatus(403);
        $this->hook($this->fawV3Webhook($b, $tx2, 'APIKEY-K2'))->assertOk()->assertJson(['authenticated' => true]);
    }

    public function test_the_browser_redirect_alone_never_marks_an_order_paid(): void
    {
        $a = $this->open($this->v3Account());
        $order = $a->order;

        // Customer lands on the success URL, but Fawaterk says the intent is unpaid.
        $this->get(route('front.fawaterak.callback', ['order' => $order, 'token' => $order->payment_link_token, 'result' => 'success']))->assertRedirect();
        $this->assertSame('pending_payment', $order->fresh()->status);
        $this->assertSame(0, $this->tickets($a));

        // After Fawaterak confirms, the very same redirect settles it.
        $this->fawV3Pays($a);
        $this->get(route('front.fawaterak.callback', ['order' => $order, 'token' => $order->payment_link_token, 'result' => 'success']))->assertRedirect();
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(2, $this->tickets($a));
    }

    // ------------------------------------------------------------------ 7-9 failed, canceled, pending

    public function test_failed_webhook_is_recorded_but_never_pays_or_issues_tickets(): void
    {
        $a = $this->open($this->v3Account());
        $p = ['transaction_key' => $a->transaction_id, 'transaction_id' => 8001, 'payment_method' => 'Visa-Mastercard', 'amount' => '300.00', 'paidCurrency' => 'EGP', 'errorMessage' => 'Payment declined Code.4516', 'response' => '{"gatewayCode":"DECLINED"}'];
        $p['hashKey'] = hash_hmac('sha256', 'TransactionId=8001&TransactionKey='.$a->transaction_id.'&PaymentMethod=Visa-Mastercard', 'VENDOR-V3');

        $this->hook($p)->assertOk();

        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame('failed', $a->fresh()->displayStatus());
        $this->assertSame('pending_payment', $a->order->fresh()->status);
        $this->assertSame(0, $this->tickets($a));
        $this->assertSame('payment.failed', WebhookEvent::query()->latest('id')->value('event_type'));
    }

    public function test_cancel_or_expired_reference_webhook_changes_nothing(): void
    {
        $a = $this->open($this->v3Account());
        $p = ['referenceId' => 4455, 'status' => 'EXPIRED', 'paymentMethod' => 'Aman', 'transactionId' => 8002, 'transactionKey' => $a->transaction_id];
        $p['hashKey'] = hash_hmac('sha256', 'referenceId=4455&PaymentMethod=Aman', 'VENDOR-V3');

        $this->hook($p)->assertOk();

        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame('pending_payment', $a->order->fresh()->status);
        $this->assertSame(0, $this->tickets($a));
    }

    public function test_pending_payment_stays_pending_until_fawaterk_confirms_it_paid(): void
    {
        $a = $this->open($this->v3Account());

        $this->hook($this->fawV3Webhook($a, 0, 'VENDOR-V3', 'pending', ['payment_method' => 'Fawry', 'referenceNumber' => 'FW-123']))->assertOk()->assertJson(['outcome' => 'pending']);

        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame('pending_payment', $a->order->fresh()->status);
        $this->assertSame('FW-123', $a->fresh()->provider_reference);
        $this->assertSame(0, $this->tickets($a));
    }

    public function test_a_forged_paid_webhook_cannot_pay_an_order_because_the_provider_is_asked(): void
    {
        $a = $this->open($this->v3Account());

        // Correctly signed (e.g. leaked key) yet Fawaterk says unpaid: nothing is settled from the body.
        $this->hook($this->fawV3Webhook($a, 7777, 'VENDOR-V3'))->assertOk()->assertJson(['outcome' => 'pending']);
        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame(0, $this->tickets($a));
    }

    // ------------------------------------------------------------------ 10-11 webhook authentication

    public function test_invalid_and_missing_signatures_are_rejected_and_never_processed(): void
    {
        $a = $this->open($this->v3Account());
        $tx = $this->fawV3Pays($a);

        $bad = $this->fawV3Webhook($a, $tx, 'WRONG-KEY');
        $this->hook($bad)->assertStatus(403);

        $missing = $this->fawV3Webhook($a, $tx, 'VENDOR-V3');
        unset($missing['transactionHashKey']);
        $this->hook($missing)->assertStatus(403);

        // tampered body with a once-valid hash
        $good = $this->fawV3Webhook($a, $tx, 'VENDOR-V3');
        $this->hook(['payment_method' => 'Fawry'] + $good)->assertStatus(403);

        $this->assertSame('initiated', $a->fresh()->status, 'rejected deliveries are not processed even though Fawaterk would confirm payment');
        $this->assertSame(0, $this->tickets($a));
        $this->assertGreaterThanOrEqual(1, WebhookEvent::query()->count());
        $this->assertSame(0, WebhookEvent::query()->where('signature_status', 'valid')->count(), 'no forged delivery is ever recorded as authentic');
    }

    public function test_unknown_transaction_keys_are_matched_to_nothing(): void
    {
        $this->open($this->v3Account());
        $ghost = new PaymentAttempt(['transaction_id' => '11111111-2222-3333-4444-555555555555', 'amount' => 300]);

        $this->hook($this->fawV3Webhook($ghost, 1, 'VENDOR-V3'))->assertOk()->assertJson(['matched' => false]);
        $this->assertSame(0, PaymentAttempt::where('status', 'paid')->count());
    }

    // ------------------------------------------------------------------ 12-13 duplicates, out of order

    public function test_duplicate_and_replayed_webhooks_issue_tickets_once(): void
    {
        $a = $this->open($this->v3Account());
        $tx = $this->fawV3Pays($a);
        $p = $this->fawV3Webhook($a, $tx, 'VENDOR-V3');

        $this->hook($p)->assertOk();
        $this->hook($p)->assertOk();
        $this->hook($p)->assertOk();
        app(PaymentService::class)->refresh($a->order->fresh(), null, 'fawaterak');

        $this->assertSame(2, $this->tickets($a));
        $this->assertSame(2, \App\Models\Ticket::where('order_id', $a->order_id)->count());
        Mail::assertSent(OrderTicketsIssuedMail::class, 1);
        Mail::assertSent(HolderTicketsIssuedMail::class, 2);
        $this->assertSame(1, WebhookEvent::query()->where('event_type', 'payment.succeeded')->count());
        $this->assertSame(3, (int) WebhookEvent::query()->where('event_type', 'payment.succeeded')->value('deliveries'));
        $this->assertSame(1, PaymentAttempt::where('order_id', $a->order_id)->where('status', 'paid')->count());
    }

    public function test_late_failed_or_pending_notifications_never_overwrite_a_paid_attempt(): void
    {
        $a = $this->open($this->v3Account());
        $tx = $this->fawV3Pays($a);
        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-V3'))->assertOk();

        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-V3', 'pending'))->assertOk();
        $failed = ['transaction_key' => $a->transaction_id, 'transaction_id' => $tx, 'payment_method' => 'Visa-Mastercard', 'errorMessage' => 'late decline'];
        $failed['hashKey'] = hash_hmac('sha256', 'TransactionId='.$tx.'&TransactionKey='.$a->transaction_id.'&PaymentMethod=Visa-Mastercard', 'VENDOR-V3');
        $this->hook($failed)->assertOk();

        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame('paid', $a->order->fresh()->status);
        $this->assertSame('paid', $a->fresh()->displayStatus());
        $this->assertSame(2, $this->tickets($a));
    }

    // ------------------------------------------------------------------ 14 expired attempts

    public function test_attempts_older_than_the_reconcile_window_are_not_checked_or_settled(): void
    {
        $a = $this->open($this->v3Account());
        $this->fawV3Pays($a);
        PaymentAttempt::query()->whereKey($a->id)->update(['created_at' => now()->subHours(60)]);

        $this->assertCount(0, app(PaymentService::class)->reconcile());
        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame(0, $this->allCalls('getTransactionData'));
    }

    // ------------------------------------------------------------------ 15-16 timeouts, unexpected responses

    public function test_a_timeout_while_creating_fails_the_attempt_without_a_checkout_url(): void
    {
        $acc = $this->v3Account();
        $order = $this->makePendingOrder($this->customer, null, 2, 150, 'fawaterak_card');
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        $this->fawV3Mode = 'timeout';

        try {
            app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
            $this->fail('A timeout must not produce a checkout URL.');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('csecret', $e->getMessage());
        }
        $a = $order->paymentAttempts()->firstOrFail();
        $this->assertSame('failed', $a->status);
        $this->assertSame(1, $this->allCalls('/api/v3/createTransaction'), 'creation is never retried automatically (no idempotency key is documented)');
        $this->assertSame('pending_payment', $order->fresh()->status);
    }

    public function test_a_lookup_timeout_keeps_the_payment_pending_and_never_pays_it(): void
    {
        $a = $this->open($this->v3Account());
        $this->fawV3Pays($a);
        $this->fawV3Mode = 'lookup_timeout';

        $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame(0, $this->tickets($a));

        $this->fawV3Mode = 'ok'; // service back: the next check settles it
        $this->assertSame(PaymentService::OUTCOME_PAID, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame(2, $this->tickets($a));
    }

    public function test_unexpected_provider_answers_are_never_treated_as_paid(): void
    {
        $acc = $this->v3Account();
        $a = $this->open($acc);
        $this->fawV3Pays($a);

        foreach (['http500', 'garbage'] as $mode) {
            $this->fawV3Mode = $mode;
            $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($a->fresh()), $mode);
        }
        $this->fawV3Mode = 'ok';

        // paid flag without a persisted transaction id
        $this->fawV3[$a->transaction_id]['extra'] = ['transaction_id' => 0];
        $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($a->fresh()));
        // a different intent echoed back
        $this->fawV3[$a->transaction_id]['extra'] = ['intent_key' => '99999999-9999-9999-9999-999999999999'];
        $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($a->fresh()));

        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame(0, $this->tickets($a));
    }

    public function test_an_unexpected_creation_answer_does_not_open_a_payment(): void
    {
        $acc = $this->v3Account();
        $order = $this->makePendingOrder($this->customer, null, 2, 150, 'fawaterak_card');
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();

        foreach (['garbage', 'create_error', 'http500'] as $mode) {
            $this->fawV3Mode = $mode;
            try {
                app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
                $this->fail("$mode must not open a payment");
            } catch (\RuntimeException) {
                // expected
            }
        }
        $this->assertSame(3, $order->paymentAttempts()->where('status', 'failed')->count());
        $this->assertSame(0, $order->paymentAttempts()->whereNotNull('transaction_id')->count());
    }

    // ------------------------------------------------------------------ 17-18 wrong references, amount / currency

    public function test_a_transaction_that_belongs_to_another_attempt_or_merchant_cannot_settle_this_one(): void
    {
        $acc = $this->v3Account();
        $a = $this->open($acc);
        $b = $this->open($acc);
        $this->fawV3Pays($b);

        // The provider echoes OUR attempt reference in pay_load: attempt A is not B's payment.
        $this->fawV3[$a->transaction_id] = array_merge($this->fawV3[$b->transaction_id], ['pay_load' => ['attempt' => $b->internal_reference]]);
        $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame('initiated', $a->fresh()->status);

        // Another merchant's intent is invisible to our OAuth client (Fawaterk answers 422).
        $other = $this->v3Account('Other');
        $c = $this->open($other);
        $this->fawV3Pays($c);
        $this->fawV3[$c->transaction_id]['owner'] = 'someone-else';
        $this->assertSame(PaymentService::OUTCOME_PENDING, app(PaymentService::class)->refreshAttempt($c->fresh()));
        $this->assertSame('initiated', $c->fresh()->status);
    }

    public function test_amount_and_currency_mismatches_are_rejected_and_the_order_stays_unpaid(): void
    {
        $acc = $this->v3Account();

        $a = $this->open($acc);
        $this->fawV3Pays($a, ['total' => 1.0]);
        $this->assertSame(PaymentService::OUTCOME_MISMATCH, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame('failed', $a->fresh()->status);
        $this->assertSame('amount_mismatch', $a->fresh()->failure_reason);
        $this->assertSame('pending_payment', $a->order->fresh()->status);
        $this->assertSame(0, $this->tickets($a));

        $b = $this->open($acc);
        $this->fawV3Pays($b, ['currency' => 'USD']);
        $this->assertSame(PaymentService::OUTCOME_MISMATCH, app(PaymentService::class)->refreshAttempt($b->fresh()));
        $this->assertSame('currency_mismatch', $b->fresh()->failure_reason);
        $this->assertSame(0, $this->tickets($b));
    }

    // ------------------------------------------------------------------ 19 reconciliation, duplicate payment

    public function test_reconciliation_settles_payments_whose_webhook_was_lost_and_leaves_unpaid_ones_alone(): void
    {
        $acc = $this->v3Account();
        $paid = $this->open($acc);
        $unpaid = $this->open($acc);
        $this->fawV3Pays($paid);
        PaymentAttempt::query()->whereIn('id', [$paid->id, $unpaid->id])->update(['created_at' => now()->subMinutes(10)]);

        $settled = app(PaymentService::class)->reconcile();

        $this->assertCount(1, $settled);
        $this->assertSame('paid', $paid->fresh()->status);
        $this->assertSame('initiated', $unpaid->fresh()->status);
        $this->assertSame(2, $this->tickets($paid));
        $this->assertSame(0, $this->tickets($unpaid));

        app(PaymentService::class)->reconcile(); // again: nothing changes
        Mail::assertSent(OrderTicketsIssuedMail::class, 1);
    }

    public function test_a_second_payment_for_an_already_paid_order_is_flagged_not_fulfilled_twice(): void
    {
        $acc = $this->v3Account();
        $first = $this->open($acc);
        $this->fawV3Pays($first);
        app(PaymentService::class)->refreshAttempt($first->fresh());

        // customer opened a second session for the same order and paid it too
        $order = $first->order->fresh();
        $order->forceFill(['status' => 'pending_payment'])->saveQuietly();
        $second = $this->open($acc);
        $second->forceFill([])->save();
        $order->forceFill(['status' => 'paid'])->saveQuietly();
        $secondForSame = PaymentAttempt::create(['order_id' => $order->id, 'provider' => 'fawaterak', 'api_version' => 'v3', 'method_code' => 'fawaterak_card', 'amount' => $order->total_amount, 'currency' => 'EGP', 'status' => 'initiated',
            'transaction_id' => '00000000-0000-4000-8000-000000000001', 'integration_account_id' => $acc->id, 'internal_reference' => PaymentAttempt::newInternalReference()]);
        $this->fawV3[$secondForSame->transaction_id] = ['owner' => 'cid-V3', 'paid' => true, 'tx' => 9100, 'total' => (float) $order->total_amount, 'currency' => 'EGP', 'pay_load' => ['attempt' => $secondForSame->internal_reference], 'extra' => []];

        $this->assertSame(PaymentService::OUTCOME_ALREADY_PAID, app(PaymentService::class)->refreshAttempt($secondForSame->fresh()));
        $this->assertSame('duplicate_payment', data_get($secondForSame->fresh()->meta, 'needs_review'));
        $this->assertSame(2, IssuedTicket::where('order_id', $order->id)->count());
    }

    // ------------------------------------------------------------------ 22 refunds

    private function refundable(IntegrationAccount $acc, float $unit = 150): PaymentAttempt
    {
        $acc->forceFill(['refund_enabled_at' => now()])->save();
        $a = $this->open($acc, 'fawaterak_card', $unit);
        $this->fawV3Pays($a);
        app(PaymentService::class)->refreshAttempt($a->fresh());

        return $a->fresh();
    }

    private function staff(): User
    {
        $this->withoutMiddleware(EnsureAdminPanelAccess::class);
        foreach (['payments.refunds.create', 'payments.refunds.view', 'orders.view'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        return tap(User::factory()->create())->givePermissionTo(['payments.refunds.create', 'payments.refunds.view', 'orders.view']);
    }

    private function refund(PaymentAttempt $a, string $amount = '100', string $key = null, array $options = ['no_tickets' => true]): PaymentRefund
    {
        return app(RefundService::class)->request($a, $this->staff(), 'partial', $amount, 'customer cancelled the event', $key ?? (string) \Illuminate\Support\Str::uuid(), $options);
    }

    public function test_a_v3_payment_is_refunded_through_the_api_but_the_acknowledgement_alone_confirms_nothing(): void
    {
        $a = $this->refundable($this->v3Account());
        $this->assertSame('api', app(RefundService::class)->capability($a)->mode);

        $r = $this->refund($a, '100');

        $call = collect($this->httpLog)->last(fn ($l) => isset($l['refund_call']))['refund_call']['body'];
        $this->assertSame('3', $call['refund_type']);
        $this->assertSame((int) $a->provider_order_id, $call['refund_id'], 'linked to the original numeric transaction');
        $this->assertEquals(100.0, $call['refundable_amount']);
        $this->assertSame('Other', $call['reason']);
        $this->assertStringContainsString($r->internal_reference, $call['comment']);
        $this->assertSame(PaymentRefund::PROCESSING, $r->fresh()->status, '"Refunded successfully" is only an acknowledgement');
        $this->assertSame('paid', $a->order->fresh()->status);
        $this->assertSame(0, \App\Models\Ticket::where('order_id', $a->order_id)->where('status', 'canceled')->count());
    }

    public function test_the_same_refund_submitted_twice_creates_one_provider_request(): void
    {
        $a = $this->refundable($this->v3Account());
        $this->refund($a, '100', 'same-key');
        $this->refund($a, '100', 'same-key');
        $this->assertCount(1, $this->fawV3Refunds);

        // a different request while the first is still in flight is refused
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->refund($a, '50');
    }

    public function test_a_signed_refund_approval_is_evidence_and_completes_the_refund_only_when_enabled(): void
    {
        $a = $this->refundable($this->v3Account());
        $ticket = \App\Models\Ticket::where('order_id', $a->order_id)->orderBy('id')->firstOrFail();
        $r = $this->refund($a, '150', null, ['tickets' => [$ticket->id]]);
        $p = ['transactionId' => (int) $a->provider_order_id, 'amount' => '150.00', 'currency' => 'EGP', 'status' => 1, 'reason' => 'Other', 'approvedAt' => '2026-12-12 10:00:00'];
        $p['hashKey'] = hash_hmac('sha256', 'transactionId='.$p['transactionId'].'&amount=150.00&currency=EGP', 'VENDOR-V3');

        // default: evidence recorded, money NOT assumed returned
        $this->hook($p)->assertOk()->assertJson(['authenticated' => true]);
        $this->assertSame(PaymentRefund::PROCESSING, $r->fresh()->status);
        $this->assertNotSame('canceled', $ticket->fresh()->status, 'no ticket is cancelled on an acknowledgement or an unconfirmed approval');
        $this->assertTrue((bool) data_get($r->fresh()->meta, 'provider_approval.authenticated'));
        $this->hook($p)->assertOk(); // replay: nothing new
        $this->assertCount(1, array_filter((array) data_get($r->fresh()->meta, 'timeline'), fn ($t) => ($t['event'] ?? '') === 'provider_approval_received'));

        // unsigned / wrongly signed refund notices are never acted on
        $this->hook(array_merge($p, ['hashKey' => 'bad']))->assertStatus(403);
        $this->assertSame(PaymentRefund::PROCESSING, $r->fresh()->status);

        // once the operator has confirmed in the sandbox that "approved" = money returned
        config(['payments.fawaterak.v3.refund_approval_completes' => true]);
        app(RefundService::class)->inquire($r->fresh());
        $this->assertSame(PaymentRefund::SUCCEEDED, $r->fresh()->status);
        $this->assertSame('canceled', $ticket->fresh()->status, 'tickets are cancelled only once the refund outcome is confirmed');
    }

    public function test_refund_rejections_timeouts_and_tiny_amounts_never_report_success_or_resend(): void
    {
        $acc = $this->v3Account();

        $a = $this->refundable($acc);
        $this->fawV3RefundMode = 'reject';
        $this->assertSame(PaymentRefund::REJECTED, $this->refund($a, '100')->fresh()->status);

        $b = $this->refundable($acc);
        $this->fawV3RefundMode = 'timeout';
        $rb = $this->refund($b, '100');
        $this->assertSame(PaymentRefund::UNKNOWN, $rb->fresh()->status);
        $this->assertCount(0, $this->fawV3Refunds, 'an unknown outcome is never re-sent automatically');

        $c = $this->refundable($acc);
        $this->fawV3RefundMode = 'accept';
        $this->assertSame(PaymentRefund::REJECTED, $this->refund($c, '0.50')->fresh()->status, 'below the documented 1.00 minimum');
        $this->assertCount(0, $this->fawV3Refunds);
    }

    public function test_v2_payments_stay_on_the_manual_refund_workflow(): void
    {
        $acc = $this->account('fawaterak', 'Old', ['api_version' => 'v2']);
        $acc->forceFill(['refund_enabled_at' => now()])->save();
        $order = $this->makePendingOrder($this->customer, null, 2, 150, 'fawaterak_card');
        $a = PaymentAttempt::create(['order_id' => $order->id, 'provider' => 'fawaterak', 'method_code' => 'fawaterak_card', 'amount' => 300, 'currency' => 'EGP', 'status' => 'paid', 'transaction_id' => '4242',
            'integration_account_id' => $acc->id, 'internal_reference' => PaymentAttempt::newInternalReference(), 'paid_at' => now()]);

        $cap = app(RefundService::class)->capability($a);
        $this->assertSame('manual', $cap->mode);
        $this->assertStringContainsString('API v2', (string) $cap->note);
    }

    // ------------------------------------------------------------------ 23 historical v2 payments and version binding

    public function test_existing_v2_attempts_keep_using_v2_even_after_the_account_is_switched_to_v3(): void
    {
        $acc = $this->account('fawaterak', 'Mig', ['api_version' => 'v2']);
        $old = $this->open($acc);
        $this->assertSame('v2', $old->api_version);
        $this->assertStringStartsWith('INV-', $old->transaction_id);

        // activate v3 for NEW payments on the same merchant account
        $acc->forceFill(['config' => $acc->config + ['client_id' => 'cid-Mig', 'api_url' => 'https://staging.fawaterk.com'] , 'secrets' => $acc->secrets + ['client_secret' => 'csecret-Mig']])->save();
        $acc->config = array_merge($acc->config, ['api_version' => 'v3']);
        $acc->save();

        $this->fawInvoices[$old->transaction_id]['paid'] = true;
        $this->assertSame(PaymentService::OUTCOME_PAID, app(PaymentService::class)->refreshAttempt($old->fresh()), 'verified through the v2 invoice lookup');
        $this->assertSame(0, $this->allCalls('/api/v3/getTransactionData'), 'a v2 invoice is never looked up through v3');
        $this->assertSame('paid', $old->order->fresh()->status);

        $new = $this->open($acc->fresh());
        $this->assertSame('v3', $new->api_version);
    }

    public function test_a_v3_attempt_keeps_using_v3_after_rolling_the_account_back_to_v2(): void
    {
        $acc = $this->v3Account('Roll');
        $a = $this->open($acc);
        $tx = $this->fawV3Pays($a);

        $acc->config = array_merge($acc->config, ['api_version' => 'v2']); // rollback of the switch for new payments
        $acc->save();

        $this->assertSame(PaymentService::OUTCOME_PAID, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame(0, $this->allCalls('getInvoiceData'));
        $this->assertSame((string) $tx, $a->fresh()->provider_order_id);
    }

    public function test_the_api_version_of_an_attempt_cannot_be_changed_and_legacy_rows_read_as_v2(): void
    {
        $a = $this->open($this->v3Account());
        $this->expectException(\LogicException::class);
        $a->update(['api_version' => 'v2']);
    }

    public function test_legacy_attempts_without_a_stored_version_are_v2(): void
    {
        $attempt = new PaymentAttempt(['provider' => 'fawaterak']);
        $this->assertSame('v2', $attempt->fawaterakApiVersion());
    }

    public function test_numeric_ids_of_v2_invoices_and_v3_transactions_never_cross_match_in_webhooks(): void
    {
        $acc2 = $this->account('fawaterak', 'Old2', ['api_version' => 'v2'], ['vendor_key' => 'V2KEY']);
        $v2 = $this->open($acc2);
        $acc3 = $this->v3Account('New3');
        $v3 = $this->open($acc3);
        $tx = $this->fawV3Pays($v3);

        // a v3 webhook whose numeric id equals a v2 attempt's id must still only address the v3 attempt
        $v2->forceFill([])->save();
        PaymentAttempt::query()->whereKey($v2->id)->update(['transaction_id' => (string) $tx]);
        $this->hook($this->fawV3Webhook($v3, $tx, 'VENDOR-New3'))->assertOk();

        $this->assertSame('paid', $v3->fresh()->status);
        $this->assertSame('initiated', $v2->fresh()->status);
    }

    // ------------------------------------------------------------------ 24 configuration and credential errors

    public function test_incomplete_or_wrong_v3_credentials_never_open_a_payment(): void
    {
        $order = $this->makePendingOrder($this->customer, null, 2, 150, 'fawaterak_card');

        // missing client secret
        $acc = $this->v3Account('NoSecret', [], []);
        $acc->forceFill(['secrets' => ['api_key' => 'x']])->save();
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        try {
            app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
            $this->fail('no client secret');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not available', $e->getMessage());
        }
        $this->assertSame(0, $this->allCalls('/oauth/token'));

        // rejected client secret
        $bad = $this->v3Account('BadSecret', [], ['client_secret' => 'wrong']);
        $order2 = $this->makePendingOrder($this->customer, null, 2, 150, 'fawaterak_card');
        $order2->forceFill(['integration_account_id' => $bad->id])->saveQuietly();
        try {
            app(PaymentService::class)->start($order2->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
            $this->fail('wrong secret');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rejected', $e->getMessage());
            $this->assertStringNotContainsString('wrong', $e->getMessage());
        }
        $this->assertSame('failed', $order2->paymentAttempts()->firstOrFail()->status);
    }

    public function test_credentials_are_only_ever_sent_to_a_fawaterk_https_host(): void
    {
        $acc = $this->v3Account('Evil', ['api_url' => 'https://evil.example.com/api/v2']);
        $creds = app(\App\Services\FawaterakService::class)->v3Credentials($acc);
        $this->assertFalse($creds->isComplete());

        $this->assertSame('https://app.fawaterk.com', \App\Services\Fawaterak\FawaterakV3Credentials::normalizeBase('https://app.fawaterk.com/api/v2'));
        $this->assertSame('', \App\Services\Fawaterak\FawaterakV3Credentials::normalizeBase('http://app.fawaterk.com'));
        $this->assertSame('', \App\Services\Fawaterak\FawaterakV3Credentials::normalizeBase('https://fawaterk.com.evil.test'));
    }

    public function test_the_connection_test_authenticates_and_flags_stale_v2_method_ids_without_creating_a_payment(): void
    {
        $acc = $this->v3Account('Conn', ['supported_methods' => 'fawaterak_card,fawaterak_apple_pay', 'v3_provider_apple_pay' => '99']);

        $r = app(\App\Integrations\ConnectionTester::class)->test($acc);

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['verified']);
        $this->assertStringContainsString('no payment was created', $r['message']);
        $this->assertStringContainsString('fawaterak_apple_pay = 99', $r['message']);
        $this->assertSame(0, $this->allCalls('createTransaction'));
        $this->assertStringNotContainsString('csecret', $r['message']);
    }

    public function test_secrets_are_not_stored_in_webhook_events_attempt_meta_or_the_v3_cache(): void
    {
        $a = $this->open($this->v3Account());
        $tx = $this->fawV3Pays($a);
        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-V3'))->assertOk();

        $stored = json_encode([WebhookEvent::all()->toArray(), $a->fresh()->toArray()]);
        foreach (['csecret-V3', 'APIKEY-V3', 'VENDOR-V3', 'transactionHashKey', 'v3tok-'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $cached = (string) Cache::get('fawaterak:v3:token:'.\App\Services\Fawaterak\FawaterakV3Credentials::forAccount($a->integrationAccount)->fingerprint());
        $this->assertNotSame('', $cached, 'the token is cached');
        $this->assertStringNotContainsString('v3tok-', $cached, 'the cached token is encrypted');
    }

    public function test_the_oauth_token_is_cached_and_a_revoked_token_triggers_one_fresh_login(): void
    {
        $acc = $this->v3Account();
        $a = $this->open($acc);
        $this->open($acc);
        $this->assertSame(1, $this->allCalls('/oauth/token'), 'one login serves many calls');

        Cache::flush();
        $this->fawV3Pays($a);
        app(PaymentService::class)->refreshAttempt($a->fresh());
        $this->assertSame(2, $this->allCalls('/oauth/token'));
    }

    // ------------------------------------------------------------------ cut-over report

    public function test_the_v2_cutover_report_lists_open_v2_attempts_and_settles_only_what_fawaterk_confirms(): void
    {
        $acc = $this->account('fawaterak', 'Cut', ['api_version' => 'v2']);
        $open = $this->open($acc);
        $paid = $this->open($acc);
        $this->fawInvoices[$paid->transaction_id]['paid'] = true;
        $v3 = $this->open($this->v3Account('Cut3'));

        $this->artisan('fawaterak:v2-outstanding', ['--settle' => true])->assertSuccessful()
            ->expectsOutputToContain('Open Fawaterk v2 attempts: 2')->expectsOutputToContain('still unpaid');

        $this->assertSame('paid', $paid->fresh()->status);
        $this->assertSame('initiated', $open->fresh()->status);
        $this->assertSame('initiated', $v3->fresh()->status, 'v3 attempts are not part of the v2 report');
    }

    public function test_the_health_command_reports_per_version_and_alerts_on_missing_tickets(): void
    {
        $a = $this->open($this->v3Account('Health'));
        $this->fawV3Pays($a);
        app(PaymentService::class)->refreshAttempt($a->fresh());

        $this->artisan('fawaterak:health')->assertSuccessful()->expectsOutputToContain('v3: attempts 1 | paid 1');

        Order::query()->whereKey($a->order_id)->update(['tickets_generated_at' => null]);
        $this->artisan('fawaterak:health')->assertFailed()->expectsOutputToContain('have no tickets issued');
    }
}
