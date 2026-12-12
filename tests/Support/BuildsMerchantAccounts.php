<?php

namespace Tests\Support;

use App\Models\IntegrationAccount;
use App\Models\PaymentAttempt;
use Illuminate\Support\Facades\Http;

/** Mock merchant accounts + a stateful Paymob/Fawaterak double. No real gateway is ever contacted. */
trait BuildsMerchantAccounts
{
    /** @var array<string, array<string, mixed>> paymob transactions keyed by id; owner = the API key that may read them */
    protected array $paymobTx = [];
    /** @var array<string, array<string, mixed>> fawaterak invoices keyed by id; owner = bearer key */
    protected array $fawInvoices = [];
    protected array $httpLog = [];
    /** accept | reject | server_error | timeout */
    protected string $paymobRefundMode = 'accept';
    protected int $paymobRefundSeq = 9000;
    /** @var array<string, array<string, mixed>> Fawaterk v3 payment intents keyed by intent_key (owner = OAuth client id) */
    protected array $fawV3 = [];
    /** ok | timeout | http500 | garbage | create_error | token_rejected | lookup_timeout */
    protected string $fawV3Mode = 'ok';
    protected int $fawV3TxSeq = 5000;
    /** @var list<array<string, mixed>> refund requests accepted by the v3 double */
    protected array $fawV3Refunds = [];
    /** accept | reject | server_error | timeout */
    protected string $fawV3RefundMode = 'accept';
    /** payment_method_id values the v3 double lists as enabled for API integration */
    protected array $fawV3EnabledMethods = [2, 4];
    /** when true every transaction/invoice LOOKUP answers HTTP 429 (provider rate limit) */
    protected bool $providerRateLimit = false;

    protected function account(string $provider, string $name, array $config = [], array $secrets = [], array $o = []): IntegrationAccount
    {
        $defaults = match ($provider) {
            'paymob' => [['iframe_id' => 'IF-'.$name, 'integration_card' => (string) $this->numericId($name), 'integration_wallet' => (string) ($this->numericId($name) + 1), 'supported_methods' => 'paymob_card,paymob_wallet'], ['api_key' => 'KEY-'.$name, 'hmac_secret' => 'HMAC-'.$name, 'secret_key' => 'SECRET-'.$name]],
            'fawaterak' => [['provider_card' => '27416', 'supported_methods' => 'fawaterak_card'], ['api_key' => 'FKEY-'.$name]],
            default => [['supported_methods' => 'fake_card,fake_wallet'], []],
        };
        $config = $config + $defaults[0];
        $secrets = $secrets + $defaults[1];

        return IntegrationAccount::create($o + [
            'provider' => $provider, 'name' => $name, 'environment' => 'sandbox', 'enabled' => true, 'status' => 'verified',
            'config' => $config, 'secrets' => $secrets, 'credential_fingerprint' => IntegrationAccount::fingerprint($config, $secrets),
        ]);
    }

    protected function numericId(string $name): int
    {
        return 1000 + (crc32($name) % 8000);
    }

    protected function fakeProviders(): void
    {
        config(['payments.live_gateways.enabled' => true, 'payments.fawaterak.verified' => false]);

        Http::fake(function ($req) {
            $url = $req->url();
            $this->httpLog[] = ['url' => $url, 'method' => $req->method(), 'key' => $req['api_key'] ?? null, 'bearer' => $req->header('Authorization')[0] ?? null, 'data' => $req->data()];

            // ---- Paymob
            if (str_ends_with($url, '/auth/tokens')) {
                return Http::response(['token' => 'tok-'.$req['api_key']], 201);
            }
            if (str_contains($url, '/ecommerce/orders')) {
                return Http::response(['id' => random_int(1000, 999999), 'merchant_order_id' => $req['merchant_order_id']], 201);
            }
            if (str_contains($url, '/acceptance/payment_keys')) {
                return Http::response(['token' => 'pk-'.$req['integration_id'].'-'.$req['auth_token']], 201);
            }
            if (preg_match('#/acceptance/void_refund/(refund|void)$#', $url, $m)) {
                $this->httpLog[count($this->httpLog) - 1]['refund_call'] = ['kind' => $m[1], 'authorization' => $req->header('Authorization')[0] ?? null, 'body' => $req->data()];
                if ($this->paymobRefundMode === 'timeout') {
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
                }
                if ($this->paymobRefundMode === 'reject') {
                    return Http::response(['message' => 'Amount exceeds the transaction amount'], 422);
                }
                if ($this->paymobRefundMode === 'server_error') {
                    return Http::response('upstream error', 502);
                }
                $parent = $this->paymobTx[(string) $req['transaction_id']] ?? null;
                $id = ++$this->paymobRefundSeq;
                $token = str_replace('Token ', '', $req->header('Authorization')[0] ?? '');
                $this->paymobTx[(string) $id] = ['id' => $id, 'owner' => $parent['owner'] ?? $token, 'merchant_order_id' => $parent['merchant_order_id'] ?? '', 'amount_cents' => $req['amount_cents'] ?? ($parent['amount_cents'] ?? 0),
                    'success' => true, 'pending' => $this->paymobRefundMode === 'pending', 'has_parent_transaction' => true, 'is_voided' => false, 'is_refunded' => false];
                if ($m[1] === 'void' && $parent) {
                    $this->paymobTx[(string) $req['transaction_id']]['is_voided'] = true;
                }

                return Http::response(['id' => $id, 'success' => true], 200);
            }
            if ($this->providerRateLimit && (preg_match('#/acceptance/transactions/#', $url) || preg_match('#/getInvoiceData/#', $url))) {
                return Http::response(['detail' => 'Too many requests'], 429, ['Retry-After' => '30']);
            }
            if (preg_match('#/acceptance/transactions/([^/?]+)#', $url, $m)) {
                $tx = $this->paymobTx[urldecode($m[1])] ?? null;
                $bearer = str_replace('Bearer ', '', $req->header('Authorization')[0] ?? '');
                if (! $tx || 'tok-'.$tx['owner'] !== $bearer) {
                    return Http::response(['detail' => 'Not found'], 404); // another merchant's transaction is invisible to this key
                }

                return Http::response(array_merge([
                    'id' => $tx['id'], 'success' => $tx['success'] ?? true, 'pending' => $tx['pending'] ?? false, 'is_voided' => $tx['is_voided'] ?? false, 'is_refunded' => $tx['is_refunded'] ?? false, 'has_parent_transaction' => $tx['has_parent_transaction'] ?? false,
                    'amount_cents' => $tx['amount_cents'], 'currency' => 'EGP', 'order' => ['merchant_order_id' => $tx['merchant_order_id']],
                ], $tx['extra'] ?? []));
            }

            // ---- Fawaterk API v3 (mock of the documented OpenAPI contract; never a real call)
            if (str_ends_with($url, '/oauth/token')) {
                if ($this->fawV3Mode === 'token_rejected' || ($req['client_secret'] ?? '') === 'wrong') {
                    return Http::response(['error' => 'invalid_client', 'message' => 'Client authentication failed'], 401);
                }

                return Http::response(['token_type' => 'Bearer', 'expires_in' => 31536000, 'access_token' => 'v3tok-'.$req['client_id']]);
            }
            if (str_contains($url, '/api/v3/')) {
                $client = str_replace('Bearer v3tok-', '', $req->header('Authorization')[0] ?? '');
                if ($this->fawV3Mode === 'timeout') {
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
                }
                if ($this->fawV3Mode === 'lookup_timeout' && str_contains($url, 'getTransactionData')) {
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
                }
                if ($this->fawV3Mode === 'http500') {
                    return Http::response('upstream error', 500);
                }
                if ($this->fawV3Mode === 'garbage') {
                    return Http::response('<html>maintenance</html>', 200);
                }
                if (str_ends_with($url, '/api/v3/getTrPaymentmethods')) {
                    return Http::response(['status' => 'success', 'data' => array_map(fn ($id) => ['payment_method_id' => $id, 'name_en' => 'Method '.$id, 'name_ar' => 'م'.$id, 'redirect' => 'true', 'integration_status' => 1], $this->fawV3EnabledMethods)]);
                }
                if (str_ends_with($url, '/api/v3/createTransaction')) {
                    if ($this->fawV3Mode === 'create_error') {
                        return Http::response(['status' => 'error', 'message' => ['cartTotal' => ['The cart total must be a number.']]], 422);
                    }
                    $intent = (string) \Illuminate\Support\Str::uuid();
                    $this->fawV3[$intent] = ['owner' => $client, 'paid' => false, 'total' => (float) $req['cartTotal'], 'currency' => $req['currency'], 'tx' => 0, 'pay_load' => $req['pay_load'] ?? null, 'extra' => []];
                    $data = isset($req['payment_method_id'])
                        ? ['intent_key' => $intent, 'expires_in' => 2592000, 'payment_data' => ['redirectTo' => 'https://staging.fawaterk.com/link/'.substr($intent, 0, 5)]]
                        : ['intent_key' => $intent, 'url' => 'https://app.fawaterk.com/ts/'.substr($intent, 0, 5), 'expires_in' => 2592000];

                    return Http::response(['status' => 'success', 'message' => 'Transaction link created', 'data' => $data]);
                }
                if (str_ends_with($url, '/api/v3/getTransactionData')) {
                    $tx = $this->fawV3[(string) $req['intent_key']] ?? null;
                    if (! $tx || $tx['owner'] !== $client) {
                        return Http::response(['status' => 'error', 'message' => 'Invalid intent_key or transaction not found'], 422); // another merchant's intent is invisible
                    }

                    return Http::response(['status' => 'success', 'data' => array_merge([
                        'intent_key' => (string) $req['intent_key'], 'transaction_id' => $tx['paid'] ? $tx['tx'] : 0, 'customer_email' => 'a@b.test', 'paid' => $tx['paid'] ? 1 : 0,
                        'paid_at' => $tx['paid'] ? now()->toDateTimeString() : null, 'status_text' => $tx['paid'] ? 'paid' : 'unpaid', 'total' => $tx['total'], 'currency' => $tx['currency'] ?? 'EGP',
                        'payment_method' => 'Visa-Mastercard', 'pay_load' => $tx['pay_load'],
                    ], $tx['extra'] ?? [])]);
                }
                if (str_ends_with($url, '/api/v3/refund/refundReasons')) {
                    return Http::response(['status' => 'success', 'data' => ['Product not available', 'Customer changed their mind', 'Other']]);
                }
                if (str_ends_with($url, '/api/v3/refund/create')) {
                    $this->httpLog[count($this->httpLog) - 1]['refund_call'] = ['kind' => 'v3', 'body' => $req->data()];
                    if ($this->fawV3RefundMode === 'timeout') {
                        throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out');
                    }
                    if ($this->fawV3RefundMode === 'reject') {
                        return Http::response(['status' => 'error', 'message' => 'Refund amount exceeds the refundable balance'], 400);
                    }
                    if ($this->fawV3RefundMode === 'server_error') {
                        return Http::response('upstream error', 502);
                    }
                    $this->fawV3Refunds[] = ['id' => 700 + count($this->fawV3Refunds), 'refundable_id' => (int) $req['refund_id'], 'refundable_amount' => (float) $req['refundable_amount'], 'status' => 'pending', 'reason' => $req['reason']];

                    return Http::response(['status' => 'success', 'message' => 'Refunded successfully']);
                }
                if (str_ends_with($url, '/api/v3/refund/index')) {
                    return Http::response(['status' => 'success', 'data' => ['data' => $this->fawV3Refunds]]);
                }

                return Http::response(['status' => 'error', 'message' => 'Not found'], 404);
            }

            // ---- Fawaterak
            if (str_ends_with($url, '/invoiceInitPay')) {
                $id = 'INV-'.random_int(10000, 99999);
                $this->fawInvoices[$id] = ['owner' => str_replace('Bearer ', '', $req->header('Authorization')[0] ?? ''), 'paid' => false, 'total' => (float) $req['cartTotal']];

                return Http::response(['status' => 'success', 'data' => ['invoice_id' => $id, 'payment_data' => ['redirectTo' => 'https://pay.example.test/'.$id]]]);
            }
            if (preg_match('#/getInvoiceData/([^/?]+)#', $url, $m)) {
                $inv = $this->fawInvoices[urldecode($m[1])] ?? null;
                $bearer = str_replace('Bearer ', '', $req->header('Authorization')[0] ?? '');
                if (! $inv || $inv['owner'] !== $bearer) {
                    return Http::response(['status' => 'error'], 404);
                }

                return Http::response(['status' => 'success', 'data' => array_merge(['invoice_id' => urldecode($m[1]), 'total' => $inv['total'], 'currency' => 'EGP', 'paid' => $inv['paid'] ? 1 : 0, 'paid_at' => $inv['paid'] ? now()->toDateTimeString() : null], $inv['extra'] ?? [])]);
            }

            return Http::response([], 404);
        });
    }

    /** A v3 merchant account (OAuth client credentials + the vendor API key that signs webhooks). */
    protected function v3Account(string $name = 'V3', array $config = [], array $secrets = [], array $o = []): IntegrationAccount
    {
        return $this->account('fawaterak', $name, $config + ['api_version' => 'v3', 'client_id' => 'cid-'.$name, 'api_url' => 'https://staging.fawaterk.com', 'v3_provider_card' => '2'], $secrets + ['client_secret' => 'csecret-'.$name, 'api_key' => 'APIKEY-'.$name, 'v3_webhook_key' => 'VENDOR-'.$name], $o);
    }

    /** Makes the v3 double report this attempt's intent as paid (as Fawaterk does after the customer pays). */
    protected function fawV3Pays(PaymentAttempt $attempt, array $o = []): int
    {
        $tx = ++$this->fawV3TxSeq;
        $this->fawV3[$attempt->transaction_id] = array_merge($this->fawV3[$attempt->transaction_id], ['paid' => true, 'tx' => $tx], $o);

        return $tx;
    }

    /** A signed v3 paid/pending webhook body exactly as documented. */
    protected function fawV3Webhook(PaymentAttempt $attempt, int $txId, string $key, string $status = 'paid', array $o = []): array
    {
        $p = $o + ['transaction_key' => $attempt->transaction_id, 'transaction_id' => $txId, 'payment_method' => 'Visa-Mastercard', 'status' => $status,
            'paidAmount' => number_format((float) $attempt->amount, 2, '.', ''), 'paidCurrency' => 'EGP'];

        return $p + ['transactionHashKey' => hash_hmac('sha256', 'TransactionId='.$p['transaction_id'].'&TransactionKey='.$p['transaction_key'].'&PaymentMethod='.$p['payment_method'], $key)];
    }

    /** Registers a successful Paymob transaction for an attempt, owned by the given API key. */
    protected function paymobPays(PaymentAttempt $attempt, string $ownerKey, string $txId, array $o = []): void
    {
        $this->paymobTx[$txId] = $o + ['id' => $txId, 'owner' => $ownerKey, 'merchant_order_id' => $attempt->reference, 'amount_cents' => (int) round($attempt->amount * 100), 'success' => true];
    }

    protected function paymobSign(array $obj, string $secret): string
    {
        $keys = ['amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success'];
        $b = fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;

        return hash_hmac('sha512', collect($keys)->map(fn ($k) => $b(data_get($obj, $k, '')))->implode(''), $secret);
    }

    protected function paymobCallbackObj(PaymentAttempt $attempt, string $txId): array
    {
        return ['id' => $txId, 'success' => true, 'pending' => false, 'amount_cents' => (int) round($attempt->amount * 100), 'currency' => 'EGP', 'is_voided' => false, 'is_refunded' => false,
            'order' => ['id' => 55, 'merchant_order_id' => $attempt->reference]];
    }
}
