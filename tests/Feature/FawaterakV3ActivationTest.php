<?php

namespace Tests\Feature;

use App\Integrations\ConnectionTester;
use App\Models\IntegrationAccount;
use App\Models\IssuedTicket;
use App\Models\PaymentAttempt;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Fawaterak\FawaterakV3Readiness;
use App\Services\FawaterakService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Payments\PaymentService;
use App\Support\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsMerchantAccounts;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/**
 * Version selection, explicit v3 activation and webhook-key binding. MOCKED provider only: nothing here proves Fawaterk's real sandbox.
 */
class FawaterakV3ActivationTest extends TestCase
{
    use BuildsMerchantAccounts, BuildsOrders, RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::flush();
        $this->fakeProviders();
        config(['payments.fawaterak.verified' => true, 'payments.fawaterak.v2_retirement_date' => '2027-01-01', 'payments.fawaterak.v2_retirement_timezone' => 'Africa/Cairo']);
        $this->customer = User::factory()->create();
        $this->makeMethod('fawaterak', 'fawaterak_card', ['api_key' => 'L', 'provider_key' => '2']);
        $this->makeMethod('paymob', 'paymob_card', []);
        SystemSettings::set('refund_approval_required', false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function at(string $cairo): void
    {
        Carbon::setTestNow(Carbon::parse($cairo, 'Africa/Cairo'));
    }

    private function open(IntegrationAccount $acc, float $unit = 150): PaymentAttempt
    {
        $order = $this->makePendingOrder($this->customer, null, 2, $unit, 'fawaterak_card');
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());

        return $order->paymentAttempts()->latest('id')->firstOrFail();
    }

    private function hook(array $p)
    {
        return $this->postJson(route('front.fawaterak.webhook'), $p);
    }

    private function policy(?IntegrationAccount $a, ?string $code = null): array
    {
        $p = app(FawaterakService::class)->newPaymentPolicy($a);
        if ($code) {
            $this->assertSame($code, $p['code']);
        }

        return $p;
    }

    private function offered(IntegrationAccount $a): bool
    {
        return app(PaymentGatewayManager::class)->for('fawaterak')->isConfigured(PaymentMethod::where('code', 'fawaterak_card')->first(), $a);
    }

    private function calls(string $needle): int
    {
        return collect($this->httpLog)->filter(fn ($l) => str_contains($l['url'], $needle))->count();
    }

    /** A v3 PRODUCTION account (live host) that has not been approved. */
    private function prodV3(string $name = 'P'): IntegrationAccount
    {
        return $this->v3Account($name, ['api_url' => 'https://app.fawaterk.com'], [], ['environment' => 'production']);
    }

    /** Runs the whole sandbox ladder on a sandbox account and returns it. */
    private function sandboxWithEvidence(string $name = 'SB'): IntegrationAccount
    {
        $sb = $this->v3Account($name);
        $this->assertTrue(app(ConnectionTester::class)->test($sb)['verified']);
        $a = $this->open($sb);
        $tx = $this->fawV3Pays($a);
        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-'.$name))->assertOk();
        $this->assertSame('paid', $a->fresh()->status);

        return $sb->fresh();
    }

    // ------------------------------------------------------------------ cut-off: exact instant and timezone

    public function test_the_cutoff_is_midnight_cairo_on_1_january_2027(): void
    {
        $svc = app(FawaterakService::class);

        $this->at('2026-12-31 23:59:59');
        $this->assertFalse($svc->v2Retired());
        $this->at('2027-01-01 00:00:00');
        $this->assertTrue($svc->v2Retired());

        // The same instants expressed in UTC (Cairo = UTC+2 in January).
        Carbon::setTestNow(Carbon::parse('2026-12-31 21:59:59', 'UTC'));
        $this->assertFalse($svc->v2Retired());
        Carbon::setTestNow(Carbon::parse('2026-12-31 22:00:00', 'UTC'));
        $this->assertTrue($svc->v2Retired());

        config(['payments.fawaterak.v2_retirement_date' => '']);
        $this->assertFalse($svc->v2Retired(), 'no date configured = no retirement');
    }

    // ------------------------------------------------------------------ version selection policy

    public function test_v2_selected_before_the_cutoff_uses_v2(): void
    {
        $acc = $this->account('fawaterak', 'Old', ['api_version' => 'v2']);
        $this->at('2026-12-31 23:00:00');

        $this->policy($acc, 'v2');
        $a = $this->open($acc);
        $this->assertSame('v2', $a->api_version);
        $this->assertSame(1, $this->calls('invoiceInitPay'));
    }

    public function test_cutoff_reached_while_v2_is_still_configured_makes_fawaterk_unavailable_and_never_switches_to_v3(): void
    {
        $acc = $this->account('fawaterak', 'Old', ['api_version' => 'v2']);
        // v3 credentials ARE present: the date must still not activate v3.
        $acc->update(['config' => $acc->config + ['client_id' => 'cid', 'api_url' => 'https://app.fawaterk.com'], 'secrets' => $acc->secrets + ['client_secret' => 's']]);
        $this->at('2027-01-01 00:00:01');

        $this->policy($acc->fresh(), 'v2_retired');
        $this->assertNull(app(FawaterakService::class)->apiVersionForNewPayments($acc->fresh()));
        $this->assertFalse($this->offered($acc->fresh()));

        $order = $this->makePendingOrder($this->customer, null, 1, 100, 'fawaterak_card');
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        try {
            app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
            $this->fail('A payment was opened on a retired API.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->calls('invoiceInitPay') + $this->calls('/api/v3/') + $this->calls('oauth'), 'no provider call of any version');
    }

    public function test_v3_selected_but_not_approved_is_unavailable_before_and_after_the_cutoff_without_falling_back_to_v2(): void
    {
        $acc = $this->prodV3();

        foreach (['2026-12-01 10:00:00', '2027-02-01 10:00:00'] as $when) {
            $this->at($when);
            $this->policy($acc, 'v3_not_approved');
            $this->assertFalse($this->offered($acc));
        }
        $this->assertSame(0, $this->calls('/api/v3/') + $this->calls('invoiceInitPay'));
    }

    public function test_v3_selected_with_missing_credentials_is_unavailable(): void
    {
        $acc = $this->v3Account('NoCreds', ['client_id' => ''], ['client_secret' => ''], ['environment' => 'production']);

        $this->policy($acc, 'v3_credentials_missing');
        $this->assertFalse($this->offered($acc));
    }

    public function test_an_oauth_test_alone_is_not_readiness_and_an_unready_account_cannot_be_approved(): void
    {
        $acc = $this->prodV3();
        $this->assertTrue(app(ConnectionTester::class)->test($acc)['verified'], 'OAuth + method list work');

        $s = app(FawaterakV3Readiness::class)->status($acc->fresh());
        $this->assertTrue($s['oauth']['done']);
        $this->assertTrue($s['methods']['done']);
        $this->assertFalse($s['webhook']['done']);
        $this->assertFalse($s['sandbox_payment']['done']);
        $this->assertFalse($s['approved']['done']);
        $this->assertSame(['webhook', 'sandbox_payment', 'sandbox_settlement'], app(FawaterakV3Readiness::class)->missing($acc->fresh()));
        $this->policy($acc->fresh(), 'v3_not_approved');

        $this->expectException(ValidationException::class);
        app(FawaterakV3Readiness::class)->approve($acc->fresh(), 'too early', null);
    }

    public function test_cutoff_reached_with_verified_and_approved_v3_uses_v3(): void
    {
        $sb = $this->sandboxWithEvidence();
        $prod = $this->prodV3();
        $this->assertTrue(app(ConnectionTester::class)->test($prod)['verified']);
        $prod->forceFill(['webhook_configured_at' => now()])->save();

        app(FawaterakV3Readiness::class)->approve($prod->fresh(), 'APPROVAL-1 by owner', null, $sb);

        $this->at('2027-01-02 09:00:00');
        $this->policy($prod->fresh(), 'v3');
        $this->assertTrue($this->offered($prod->fresh()));
        $this->assertSame('v3', $this->open($prod->fresh())->api_version);
        $this->assertSame(0, $this->calls('invoiceInitPay'));
    }

    public function test_approval_needs_sandbox_evidence_and_is_bound_to_the_credentials_it_was_granted_for(): void
    {
        $readiness = app(FawaterakV3Readiness::class);
        $sb = $this->sandboxWithEvidence();
        $this->assertSame([], $readiness->missing($sb), 'the sandbox account has every required rung');

        $prod = $this->prodV3();
        app(ConnectionTester::class)->test($prod);

        // a production account is not valid evidence
        $other = $this->prodV3('P2');
        try {
            $readiness->approve($prod->fresh(), 'x-ref-1', null, $other);
            $this->fail('production account accepted as evidence');
        } catch (ValidationException) {
        }
        // webhook URL not yet confirmed in the provider dashboard
        try {
            $readiness->approve($prod->fresh(), 'x-ref-2', null, $sb);
            $this->fail('approved without webhook confirmation');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('webhook', json_encode($e->errors()));
        }

        $prod->forceFill(['webhook_configured_at' => now()])->save();
        $readiness->approve($prod->fresh(), 'x-ref-3', null, $sb);
        $this->assertTrue($readiness->isApproved($prod->fresh()));

        // Changing the client secret invalidates everything.
        $fresh = $prod->fresh();
        $original = $fresh->secrets;
        $fresh->forceFill(['secrets' => ['client_secret' => 'rotated'] + $original])->save();
        $this->assertFalse($readiness->isApproved($fresh->fresh()));
        $this->assertFalse($readiness->status($fresh->fresh())['oauth']['done']);
        $this->policy($fresh->fresh(), 'v3_not_approved');

        // Revoking is immediate.
        $fresh->forceFill(['secrets' => $original])->save();
        $readiness->revoke($fresh->fresh(), null, 'test');
        $this->assertFalse($readiness->isApproved($fresh->fresh()));
        $this->policy($fresh->fresh(), 'v3_not_approved');
    }

    public function test_a_sandbox_label_on_the_live_host_gets_no_pre_approval_exemption_but_staging_does(): void
    {
        $this->policy($this->v3Account('Stg'), 'v3'); // sandbox + staging host: synthetic payments allowed, that is how evidence is produced

        $this->policy($this->v3Account('Mis', ['api_url' => 'https://app.fawaterk.com']), 'v3_not_approved'); // sandbox label, LIVE host
    }

    public function test_a_failed_v3_creation_never_falls_back_to_v2(): void
    {
        $acc = $this->v3Account('Fail');
        $this->fawV3Mode = 'create_error';

        $order = $this->makePendingOrder($this->customer, null, 1, 100, 'fawaterak_card');
        $order->forceFill(['integration_account_id' => $acc->id])->saveQuietly();
        try {
            app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', 'fawaterak_card')->first());
            $this->fail('expected a failure');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->calls('invoiceInitPay'));
        $this->assertSame(1, $this->calls('createTransaction'), 'exactly one attempt, never retried');
    }

    public function test_the_kill_switch_removes_fawaterk_for_new_payments_but_leaves_paymob_and_existing_attempts_alone(): void
    {
        $acc = $this->v3Account('KS');
        $a = $this->open($acc);
        $tx = $this->fawV3Pays($a);

        config(['payments.fawaterak.new_payments_enabled' => false]);
        $this->policy($acc, 'disabled');
        $this->assertFalse($this->offered($acc));

        $paymobAcc = $this->account('paymob', 'PM');
        $this->assertTrue(app(PaymentGatewayManager::class)->for('paymob')->isConfigured(PaymentMethod::where('code', 'paymob_card')->first(), $paymobAcc), 'Paymob is untouched');

        // the open v3 attempt still verifies and settles through the webhook / reconcile path
        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-KS'))->assertOk();
        $this->assertSame('paid', $a->fresh()->status);
    }

    public function test_fawaterk_being_unavailable_does_not_affect_paymob_availability_after_the_cutoff(): void
    {
        $this->at('2027-03-01 12:00:00');
        $faw = $this->account('fawaterak', 'Old', ['api_version' => 'v2']);
        $pm = $this->account('paymob', 'PM2');

        $this->assertFalse($this->offered($faw));
        $this->assertTrue(app(PaymentGatewayManager::class)->for('paymob')->isConfigured(PaymentMethod::where('code', 'paymob_card')->first(), $pm));
    }

    public function test_legacy_env_configuration_needs_the_explicit_approval_flag_for_v3(): void
    {
        config(['services.fawaterak.api_version' => 'v3', 'services.fawaterak.client_id' => 'c', 'services.fawaterak.client_secret' => 's', 'payments.fawaterak.v3_approved' => false]);
        $this->assertNull(app(FawaterakService::class)->apiVersionForNewPayments(null));
        $this->at('2027-06-01 10:00:00');
        $this->assertNull(app(FawaterakService::class)->apiVersionForNewPayments(null));

        config(['payments.fawaterak.v3_approved' => true]);
        $this->assertSame('v3', app(FawaterakService::class)->apiVersionForNewPayments(null));
    }

    // ------------------------------------------------------------------ historic v2 attempts

    public function test_pending_v2_attempts_survive_the_cutoff_and_are_never_recreated_cancelled_or_paid_without_evidence(): void
    {
        $acc = $this->account('fawaterak', 'Hist', ['api_version' => 'v2']);
        $this->at('2026-12-30 20:00:00');
        $a = $this->open($acc);
        $order = $a->order;

        $this->at('2027-01-01 08:00:00');
        $this->policy($acc, 'v2_retired');

        // The legacy inquiry endpoint is unavailable after retirement (error mock): the attempt stays open, nothing is issued or cancelled.
        $this->providerRateLimit = true;
        app(PaymentService::class)->refreshAttempt($a->fresh());
        $a = $a->fresh();
        $this->assertSame('initiated', $a->status);
        $this->assertNotSame('cancelled', $order->fresh()->status);
        $this->assertNotSame('paid', $order->fresh()->status);
        $this->assertSame(0, IssuedTicket::where('order_id', $order->id)->count());
        $this->assertSame('v2', $a->api_version, 'never re-versioned');
        $this->assertSame(1, $this->calls('invoiceInitPay'), 'no second invoice was created');

        // If the provider DOES still answer with a paid invoice it settles as before (v2 inquiry, amount and ownership checks).
        $this->providerRateLimit = false;
        $this->fawInvoices[$a->transaction_id]['paid'] = true;
        app(PaymentService::class)->refreshAttempt($a->fresh());
        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame(2, IssuedTicket::where('order_id', $order->id)->count());
    }

    // ------------------------------------------------------------------ webhook authentication

    public function test_a_webhook_signed_with_another_merchants_key_is_rejected_and_changes_nothing(): void
    {
        $a = $this->open($this->v3Account('Mine'));
        $this->v3Account('Theirs');
        $tx = $this->fawV3Pays($a);

        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-Theirs'))->assertStatus(403);
        $this->assertSame('initiated', $a->fresh()->status);
        $this->assertSame(0, IssuedTicket::where('order_id', $a->order_id)->count());
    }

    public function test_unsigned_and_unverifiable_v3_callbacks_are_never_processed(): void
    {
        $a = $this->open($this->v3Account('U'));
        $tx = $this->fawV3Pays($a);

        $p = $this->fawV3Webhook($a, $tx, 'VENDOR-U');
        unset($p['transactionHashKey']);
        $this->hook($p)->assertStatus(403);
        $this->assertSame('initiated', $a->fresh()->status);

        // an account that has NO signing key at all cannot verify anything either
        $nokey = $this->account('fawaterak', 'NoKey', ['api_version' => 'v3', 'client_id' => 'cid-NoKey', 'api_url' => 'https://staging.fawaterk.com', 'supported_methods' => 'fawaterak_card'], ['client_secret' => 'cs']);
        $b = $this->open($nokey);
        $txb = $this->fawV3Pays($b);
        $this->hook($this->fawV3Webhook($b, $txb, 'anything'))->assertStatus(403);
        $this->assertSame('initiated', $b->fresh()->status);
    }

    public function test_the_first_valid_signed_webhook_records_the_webhook_readiness_rung_and_an_invalid_one_does_not(): void
    {
        $sb = $this->v3Account('W');
        $a = $this->open($sb);
        $tx = $this->fawV3Pays($a);
        $readiness = app(FawaterakV3Readiness::class);

        $this->hook($this->fawV3Webhook($a, $tx, 'wrong'))->assertStatus(403);
        $this->assertFalse($readiness->status($sb->fresh())['webhook']['done']);

        $this->hook($this->fawV3Webhook($a, $tx, 'VENDOR-W'))->assertOk();
        $this->assertTrue($readiness->status($sb->fresh())['webhook']['done']);
    }

    // ------------------------------------------------------------------ amounts, fees, ids

    public function test_a_total_that_differs_from_the_order_is_never_paid_even_when_it_looks_like_a_customer_fee(): void
    {
        $a = $this->open($this->v3Account('Fee'));
        $this->fawV3Pays($a, ['total' => (float) $a->amount + 4.13, 'extra' => ['commission' => 4.13, 'financial_breakdown' => ['original_amount' => (float) $a->amount, 'fees' => 4.13, 'fees_currency' => 'EGP', 'settlement_amount' => (float) $a->amount - 4.13, 'settlement_currency' => 'EGP']]]);

        $this->assertSame(PaymentService::OUTCOME_MISMATCH, app(PaymentService::class)->refreshAttempt($a->fresh()));
        $this->assertSame('amount_mismatch', $a->fresh()->failure_reason);
        $this->assertNotSame('paid', $a->order->fresh()->status);
        $this->assertSame(0, IssuedTicket::where('order_id', $a->order_id)->count());
    }

    public function test_v2_method_ids_are_never_reused_for_v3_and_only_v3_specific_ids_count(): void
    {
        // provider_card = 2 is a v2 id and IS in the mocked v3 list; it must still not be sent.
        $this->open($this->v3Account('Ids', ['provider_card' => '2', 'v3_provider_card' => '']));
        $call = collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'));
        $this->assertArrayNotHasKey('payment_method_id', $call['data']);

        $this->open($this->v3Account('Ids2', ['v3_provider_card' => '2']));
        $call = collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'));
        $this->assertSame(2, $call['data']['payment_method_id']);
    }

    public function test_secrets_are_masked_and_the_connection_test_does_not_echo_them(): void
    {
        $acc = $this->v3Account('Mask');
        $masked = json_encode($acc->maskedSecrets());
        foreach (['csecret-Mask', 'VENDOR-Mask', 'APIKEY-Mask'] as $secret) {
            $this->assertStringNotContainsString($secret, $masked);
        }
        $this->assertStringNotContainsString('VENDOR-Mask', json_encode(app(ConnectionTester::class)->test($acc)));
    }

    // ------------------------------------------------------------------ payment methods without a merchant account (the "Payment Method" screen)

    private function legacyV3(): void
    {
        config(['services.fawaterak.api_version' => 'v3', 'services.fawaterak.client_id' => 'cid-ENV', 'services.fawaterak.client_secret' => 'cs-ENV',
            'services.fawaterak.v3_url' => 'https://staging.fawaterk.com', 'services.fawaterak.api_key' => 'L', 'payments.fawaterak.v3_approved' => true]);
    }

    private function openLegacy(string $code): void
    {
        $order = $this->makePendingOrder($this->customer, null, 1, 100, $code);
        app(PaymentService::class)->start($order->fresh(), PaymentMethod::where('code', $code)->first());
    }

    private function lastCreate(): array
    {
        return collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'))['data'];
    }

    public function test_a_payment_method_with_a_v3_method_id_pays_directly_without_a_merchant_account(): void
    {
        $this->legacyV3();
        $this->makeMethod('fawaterak', 'fawaterak_wallet', ['api_key' => 'L', 'provider_key' => '4', 'v3_method_id' => '4']);

        $this->openLegacy('fawaterak_wallet');
        $this->assertSame(4, $this->lastCreate()['payment_method_id'], 'straight to the wallet, like v2');
        $this->assertTrue($this->lastCreate()['redirectOption']);
    }

    public function test_without_a_v3_method_id_the_v2_key_is_not_reused_and_an_unlisted_id_falls_back_to_hosted_checkout(): void
    {
        $this->legacyV3();
        // fawaterak_card from setUp: provider_key = 2 (v2), no v3_method_id
        $this->openLegacy('fawaterak_card');
        $this->assertArrayNotHasKey('payment_method_id', $this->lastCreate());

        $this->makeMethod('fawaterak', 'fawaterak_apple_pay', ['api_key' => 'L', 'provider_key' => '99', 'v3_method_id' => '77']); // 77 not enabled in v3
        $this->openLegacy('fawaterak_apple_pay');
        $this->assertArrayNotHasKey('payment_method_id', $this->lastCreate(), 'never sent blindly: hosted checkout instead of a failed payment');
    }

    public function test_the_payment_method_screen_saves_the_v3_method_id_and_lists_v3_methods_with_server_credentials(): void
    {
        $this->legacyV3();
        foreach (['payment-methods.view', 'payment-methods.create', 'payment-methods.update'] as $p) {
            \Spatie\Permission\Models\Permission::findOrCreate($p, 'web');
        }
        $admin = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo(['payment-methods.view', 'payment-methods.create', 'payment-methods.update']));
        $this->withoutMiddleware(\App\Http\Middleware\EnsureAdminPanelAccess::class);
        $method = PaymentMethod::where('code', 'fawaterak_card')->first();

        $this->actingAs($admin)->get(route('admin.payment-methods.edit', $method))->assertOk()->assertSee('Fawaterak v3 Payment Method');

        $this->actingAs($admin)->put(route('admin.payment-methods.update', $method), [
            'name' => $method->name, 'code' => 'fawaterak_card', 'provider' => 'fawaterak', 'is_active' => 1,
            'fawaterak_api_key' => '', 'fawaterak_provider_key' => '2', 'fawaterak_v3_method_id' => '2',
        ])->assertSessionHasNoErrors();
        $cfg = $method->fresh()->config;
        $this->assertSame(['L', '2', '2'], [$cfg['api_key'], $cfg['provider_key'], $cfg['v3_method_id']], 'API key kept, v2 and v3 stored separately');

        $this->actingAs($admin)->put(route('admin.payment-methods.update', $method), [
            'name' => $method->name, 'code' => 'fawaterak_card', 'provider' => 'fawaterak', 'fawaterak_provider_key' => '2', 'fawaterak_v3_method_id' => 'abc',
        ])->assertSessionHasErrors('fawaterak_v3_method_id');

        $r = $this->actingAs($admin)->getJson(route('admin.payment-methods.fawaterak-v3-methods'))->assertOk();
        $this->assertContains('2', array_column($r->json('methods'), 'id'));
        $this->assertStringNotContainsString('cs-ENV', $r->getContent());

        config(['services.fawaterak.client_secret' => '']);
        $this->actingAs($admin)->getJson(route('admin.payment-methods.fawaterak-v3-methods'))->assertStatus(422)->assertJsonFragment(['methods' => []]);
    }

    // ------------------------------------------------------------------ two Fawaterk accounts on the Payment Methods screen

    private function secretOf(string $plain): string
    {
        return \Illuminate\Support\Facades\Crypt::encryptString($plain);
    }

    private function bearerOf(array $call): ?string
    {
        return collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/api/v3/createTransaction'))['bearer'] ?? null;
    }

    public function test_each_payment_method_pays_into_its_own_fawaterk_account(): void
    {
        $this->legacyV3(); // server .env = account A (API key "L")
        $this->makeMethod('fawaterak', 'fawaterak_wallet', ['api_key' => 'KEY-B', 'provider_key' => '4', 'v3_method_id' => '4', 'v3_client_id' => 'cid-B', 'v3_client_secret' => $this->secretOf('cs-B')]);

        $this->openLegacy('fawaterak_card');   // account A, through the server's .env client
        $this->assertSame('Bearer v3tok-cid-ENV', $this->bearerOf([]));
        $this->openLegacy('fawaterak_wallet'); // account B, through its own client
        $this->assertSame('Bearer v3tok-cid-B', $this->bearerOf([]));

        // B's payment is verified with B's client and B's signing key (its API key), never A's.
        $b = PaymentAttempt::where('method_code', 'fawaterak_wallet')->latest('id')->first();
        $tx = $this->fawV3Pays($b);
        $this->hook($this->fawV3Webhook($b, $tx, 'L'))->assertStatus(403);
        $this->assertSame('initiated', $b->fresh()->status);
        $this->hook($this->fawV3Webhook($b, $tx, 'KEY-B'))->assertOk()->assertJson(['authenticated' => true]);
        $this->assertSame('paid', $b->fresh()->status);
    }

    public function test_a_method_of_another_account_without_its_own_v3_client_is_unavailable_never_charged_to_the_server_account(): void
    {
        $this->legacyV3();
        $m = $this->makeMethod('fawaterak', 'fawaterak_wallet', ['api_key' => 'KEY-B', 'provider_key' => '4']);

        $this->assertSame('v3_credentials_missing', app(FawaterakService::class)->newPaymentPolicy(null, $m)['code']);
        $this->assertFalse(app(PaymentGatewayManager::class)->for('fawaterak')->isConfigured($m));
        $this->assertTrue(app(PaymentGatewayManager::class)->for('fawaterak')->isConfigured(PaymentMethod::where('code', 'fawaterak_card')->first()), 'account A stays available');

        $order = $this->makePendingOrder($this->customer, null, 1, 100, 'fawaterak_wallet');
        try {
            app(PaymentService::class)->start($order->fresh(), $m);
            $this->fail('opened on the wrong account');
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->calls('createTransaction'));
    }

    public function test_the_payment_method_screen_stores_the_v3_client_encrypted_and_keeps_it_when_left_blank(): void
    {
        $this->legacyV3();
        foreach (['payment-methods.view', 'payment-methods.create', 'payment-methods.update'] as $p) {
            \Spatie\Permission\Models\Permission::findOrCreate($p, 'web');
        }
        $admin = tap(User::factory()->create(), fn ($u) => $u->givePermissionTo(['payment-methods.view', 'payment-methods.create', 'payment-methods.update']));
        $this->withoutMiddleware(\App\Http\Middleware\EnsureAdminPanelAccess::class);
        $m = $this->makeMethod('fawaterak', 'fawaterak_wallet', ['api_key' => 'KEY-B', 'provider_key' => '4']);
        $m->update(['name' => 'Wallet (account B)']);
        $form = ['name' => 'Wallet (account B)', 'code' => 'fawaterak_wallet', 'provider' => 'fawaterak', 'is_active' => 1, 'fawaterak_provider_key' => '4'];

        $page = $this->actingAs($admin)->get(route('admin.payment-methods.edit', $m))->assertOk();
        $page->assertSee('v3 Client ID')->assertSee('v3 Client Secret');

        // before the client is saved, loading v3 methods explains what to do
        $this->actingAs($admin)->getJson(route('admin.payment-methods.fawaterak-v3-methods', ['method' => $m->id]))->assertStatus(422)->assertJsonFragment(['methods' => []]);

        $this->actingAs($admin)->put(route('admin.payment-methods.update', $m), $form + ['fawaterak_v3_client_id' => 'cid-B', 'fawaterak_v3_client_secret' => 'cs-B'])->assertSessionHasNoErrors();
        $raw = json_encode($m->fresh()->config);
        $this->assertStringNotContainsString('cs-B', $raw, 'the secret is encrypted at rest');
        $this->assertSame('cs-B', \App\Services\Fawaterak\FawaterakV3Credentials::forMethod($m->fresh())->clientSecret);

        $this->actingAs($admin)->put(route('admin.payment-methods.update', $m), $form + ['fawaterak_v3_client_id' => 'cid-B', 'fawaterak_v3_client_secret' => ''])->assertSessionHasNoErrors();
        $this->assertSame('cs-B', \App\Services\Fawaterak\FawaterakV3Credentials::forMethod($m->fresh())->clientSecret, 'blank keeps the stored secret');
        $this->assertSame('KEY-B', $m->fresh()->config['api_key'], 'the API key (v2 + webhook signing key) is kept');

        $page = $this->actingAs($admin)->get(route('admin.payment-methods.edit', $m))->assertOk();
        $this->assertStringNotContainsString('cs-B', $page->getContent());
        $this->assertStringNotContainsString(\Illuminate\Support\Arr::get($m->fresh()->config, 'v3_client_secret'), $page->getContent());

        // the v3 list is read with THIS method's client
        $this->actingAs($admin)->getJson(route('admin.payment-methods.fawaterak-v3-methods', ['method' => $m->id]))->assertOk();
        $this->assertSame('Bearer v3tok-cid-B', collect($this->httpLog)->last(fn ($l) => str_ends_with($l['url'], '/getTrPaymentmethods'))['bearer']);
    }
}
