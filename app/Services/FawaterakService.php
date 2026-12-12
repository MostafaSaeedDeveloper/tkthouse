<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Fawaterak\FawaterakV3Client;
use App\Services\Fawaterak\FawaterakV3Credentials;
use App\Services\Fawaterak\FawaterakV3Exception;
use App\Services\Fawaterak\FawaterakV3Readiness;
use App\Support\PaymentEnvironment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FawaterakService
{
    public function __construct(private readonly ?FawaterakV3Client $v3 = null)
    {
    }

    private function v3(): FawaterakV3Client
    {
        return $this->v3 ?? app(FawaterakV3Client::class);
    }

    /** The API version an administrator selected (account setting, else FAWATERAK_API_VERSION). Anything but an explicit "v3" means v2. */
    public function configuredVersion(?\App\Models\IntegrationAccount $account = null): string
    {
        $configured = $account ? ($account->field('api_version') ?: config('services.fawaterak.api_version')) : config('services.fawaterak.api_version');

        return strtolower(trim((string) $configured)) === 'v3' ? 'v3' : 'v2';
    }

    /**
     * THE version-selection policy for a NEW payment. Returns the API version to use, or null = "Fawaterk is unavailable for new payments".
     * Dates never choose a version: the clock can only REMOVE v2, it can never ADD v3.
     *
     *  - kill switch off                      -> null  (emergency brake)
     *  - v2 selected, before the cut-off      -> v2
     *  - v2 selected, at/after the cut-off    -> null  (no silent switch to v3, no use of the retired API)
     *  - v3 selected, not approved/verified   -> null  (before or after the cut-off; never a silent fall-back to v2)
     *  - v3 selected, credentials complete and explicitly approved -> v3
     *
     * Existing attempts never consult this: they carry their own api_version for inquiry, webhooks and refunds.
     */
    public function apiVersionForNewPayments(?\App\Models\IntegrationAccount $account = null, ?PaymentMethod $method = null): ?string
    {
        return $this->newPaymentPolicy($account, $method)['version'];
    }

    /** @return array{version: ?string, code: string, message: string} */
    public function newPaymentPolicy(?\App\Models\IntegrationAccount $account = null, ?PaymentMethod $method = null): array
    {
        if (! config('payments.fawaterak.new_payments_enabled', true)) {
            return ['version' => null, 'code' => 'disabled', 'message' => 'New Fawaterk payments are switched off (FAWATERAK_NEW_PAYMENTS_ENABLED=false).'];
        }

        if ($this->configuredVersion($account) === 'v2') {
            return $this->v2Retired()
                ? ['version' => null, 'code' => 'v2_retired', 'message' => 'Fawaterk API v2 is retired and v3 has not been selected and approved. New Fawaterk payments are unavailable.']
                : ['version' => 'v2', 'code' => 'v2', 'message' => 'API v2 (retires '.config('payments.fawaterak.v2_retirement_date').' '.config('payments.fawaterak.v2_retirement_timezone', 'Africa/Cairo').').'];
        }

        if (! $this->v3Credentials($account, $method)->isComplete()) {
            return ['version' => null, 'code' => 'v3_credentials_missing', 'message' => $account || ! $method
                ? 'Fawaterk v3 is selected but its credentials are incomplete.'
                : 'Fawaterk v3 is selected but this payment method has no v3 client ID / secret of its own, and its API key is not the server\'s.'];
        }

        // An isolated SANDBOX account on Fawaterk's staging host may run synthetic payments before approval (that is how the evidence is produced);
        // a "sandbox" label on a live host (app.fawaterk.com) gets no such exemption.
        $sandbox = $account && $account->environment === 'sandbox' && str_ends_with($this->v3Credentials($account)->baseUrl, '://staging.fawaterk.com');
        $approved = $account ? ($sandbox || app(FawaterakV3Readiness::class)->isApproved($account)) : (bool) config('payments.fawaterak.v3_approved');

        return $approved
            ? ['version' => 'v3', 'code' => 'v3', 'message' => 'API v3 (explicitly approved).']
            : ['version' => null, 'code' => 'v3_not_approved', 'message' => 'Fawaterk v3 is selected but has not been verified and approved for production use.'];
    }

    /** True once the published v2 end-of-life instant has been reached: no NEW payment may use v2 any more. Never selects v3. */
    public function v2Retired(): bool
    {
        $date = trim((string) config('payments.fawaterak.v2_retirement_date', ''));
        try {
            return $date !== '' && now()->greaterThanOrEqualTo(\Illuminate\Support\Carbon::parse($date, (string) config('payments.fawaterak.v2_retirement_timezone', 'Africa/Cairo'))->startOfDay());
        } catch (\Throwable) {
            return false;
        }
    }

    public function v3Credentials(?\App\Models\IntegrationAccount $account = null, ?PaymentMethod $method = null): FawaterakV3Credentials
    {
        return $account || ! $method ? FawaterakV3Credentials::forAccount($account) : FawaterakV3Credentials::forMethod($method);
    }

    /** The credentials that created an existing attempt: its merchant account, else its payment method, else the server's own. */
    public function v3CredentialsForAttempt(\App\Models\PaymentAttempt $attempt): FawaterakV3Credentials
    {
        if ($attempt->integration_account_id) {
            return FawaterakV3Credentials::forAccount($attempt->integrationAccount);
        }
        $method = PaymentMethod::query()->where('provider', 'fawaterak')->where('code', (string) $attempt->method_code)->first();

        return $method ? FawaterakV3Credentials::forMethod($method) : FawaterakV3Credentials::forAccount(null);
    }

    /**
     * v3: opens a payment (createTransaction) and returns the same shape as the v2 path, plus api_version = 'v3'.
     * transaction_id is the intent_key: Fawaterk v3 creates no numeric transaction until the customer pays, so the intent_key is the only
     * stable identifier of this attempt (it is also what the webhook calls transaction_key and what getTransactionData is queried with).
     */
    public function createCheckoutDataV3(Order $order, \App\Models\PaymentAttempt $attempt, ?\App\Models\IntegrationAccount $account, PaymentMethod $method): array
    {
        PaymentEnvironment::assertLiveGatewaysAllowed('fawaterak');
        if ($this->apiVersionForNewPayments($account, $method) !== 'v3') {
            throw new RuntimeException('Fawaterk v3 is not approved for new payments.');
        }

        $creds = $this->v3Credentials($account, $method);
        if (! $creds->isComplete()) {
            throw new RuntimeException('Fawaterak v3 is not configured: OAuth client ID, client secret and API URL are required.');
        }

        // Method ids: v2 ids are NOT assumed valid in v3. A v3-specific stored id is used only when Fawaterk's own v3 list (getTrPaymentmethods) contains it;
        // otherwise (or when no id is stored) the customer chooses on Fawaterk's hosted checkout (no payment_method_id), which is the documented default.
        // v2 ids (provider_* / provider_key) are NEVER reused: only ids an administrator entered for v3 count. Without one: hosted checkout.
        // Source: the merchant account's v3_provider_* field, else the payment method's own "v3 payment method" setting.
        $methodConfig = is_array($method->config) ? $method->config : [];
        $providerKey = ($account ? trim((string) $account->field('v3_'.$account->methodField($method->code))) : '') ?: trim((string) ($methodConfig['v3_method_id'] ?? ''));
        $methodId = (int) preg_replace('/[^0-9]/', '', $providerKey);
        if ($methodId > 0 && ! $this->v3MethodAvailable($creds, $methodId)) {
            Log::warning('Fawaterk v3: stored payment method id is not enabled for API integration; using hosted checkout.', ['method' => $method->code, 'payment_method_id' => $methodId]);
            $methodId = 0;
        }

        $customer = $order->loadMissing('customer')->customer;
        $total = round((float) $order->total_amount, 2);
        $callback = fn (string $result) => route('front.fawaterak.callback', ['order' => $order, 'token' => $order->payment_link_token, 'result' => $result]);

        $payload = [
            'cartTotal' => $total,
            'currency' => 'EGP',
            'customer' => [
                'first_name' => trim((string) ($customer->first_name ?? '')) ?: 'Customer',
                'last_name' => trim((string) ($customer->last_name ?? '')) ?: '-',
                'email' => trim((string) ($customer->email ?? '')) ?: 'customer@example.com',
                'phone' => trim((string) ($customer->phone ?? '')) ?: '01000000000',
                'address' => 'NA',
            ],
            'cartItems' => [['name' => 'Order #'.$order->order_number, 'price' => $total, 'quantity' => 1]],
            // Echoed back verbatim in webhooks and in getTransactionData: lets us prove which attempt a notification belongs to.
            'pay_load' => ['order_number' => (string) $order->order_number, 'attempt' => (string) $attempt->internal_reference],
            'tr_number' => (string) $attempt->internal_reference,
            'redirectionUrls' => [
                'successUrl' => $callback('success'),
                'failUrl' => $callback('failed'),
                'pendingUrl' => $callback('pending'),
                'backUrl' => $callback('back'),
                // Per-transaction webhook: v3 payments report to this application even while v2 invoices use the dashboard default. Path ends in _json.
                'webhookUrl' => route('front.fawaterak.webhook'),
            ],
            'sendEmail' => false,
            'sendSMS' => false,
        ];
        if ($methodId > 0) {
            $payload['payment_method_id'] = $methodId;
            $payload['redirectOption'] = true; // documented: forces link mode, so every method returns a page to open
        }

        try {
            $created = $this->v3()->createTransaction($creds, $payload);
        } catch (FawaterakV3Exception $e) {
            Log::error('Fawaterk v3 createTransaction failed.', ['order_id' => $order->id, 'attempt_id' => $attempt->id, 'http' => $e->httpStatus, 'error' => $e->getMessage()]);
            throw new RuntimeException($e->getMessage());
        }

        return [
            'url' => $created['url'],
            'transaction_id' => $created['intent_key'],
            'invoice_key' => '',
            'transaction_url' => $created['url'],
            'api_version' => 'v3',
            'provider_payload' => ['intent_key' => $created['intent_key'], 'expires_in' => $created['expires_in'], 'data_fields' => $created['raw_keys'], 'payment_method_id' => $methodId ?: null],
        ];
    }

    private function v3MethodAvailable(FawaterakV3Credentials $creds, int $methodId): bool
    {
        try {
            $ids = Cache::remember('fawaterak:v3:methods:'.$creds->fingerprint(), 300, fn () => array_column($this->v3()->paymentMethods($creds), 'payment_method_id'));
        } catch (\Throwable $e) {
            Log::warning('Fawaterk v3 payment-method list unavailable.', ['error' => $e->getMessage()]);

            return false;
        }

        return in_array($methodId, $ids, true);
    }

    public function createCheckoutData(Order $order, ?\App\Models\IntegrationAccount $account = null, ?PaymentMethod $paymentMethod = null): array
    {
        PaymentEnvironment::assertLiveGatewaysAllowed('fawaterak');
        if ($this->v2Retired()) {
            throw new RuntimeException('Fawaterk API v2 is retired; no new v2 payment may be created.');
        }

        $method = $paymentMethod ?? PaymentMethod::query()
            ->where('code', (string) $order->payment_method)
            ->where('provider', 'fawaterak')
            ->where('is_active', true)
            ->first();

        if (! $method) {
            throw new RuntimeException('Selected Fawaterak payment method is disabled.');
        }

        $config = is_array($method->config) ? $method->config : [];
        $apiKey = $account ? trim((string) $account->secret('api_key')) : trim((string) ($config['api_key'] ?? config('services.fawaterak.api_key', '')));

        if ($apiKey === '') {
            throw new RuntimeException('Fawaterak API key is not configured.');
        }

        $providerKey = $account ? trim((string) $account->field($account->methodField($method->code))) : trim((string) ($config['provider_key'] ?? ''));

        if ($providerKey === '') {
            throw new RuntimeException('Fawaterak payment method ID (provider_key) is not configured.');
        }

        $paymentId = (int) preg_replace('/[^0-9]/', '', $providerKey);

        if ($paymentId === 0) {
            throw new RuntimeException('Fawaterak provider_key must be a numeric payment method ID.');
        }

        $customer  = $order->loadMissing('customer')->customer;
        $firstName = trim((string) ($customer->first_name ?? '')) ?: 'Customer';
        $lastName  = trim((string) ($customer->last_name  ?? '')) ?: '-';
        $phone     = trim((string) ($customer->phone      ?? '')) ?: '01000000000';
        $email     = trim((string) ($customer->email      ?? '')) ?: 'customer@example.com';

        $successUrl = route('front.fawaterak.callback', [
            'order' => $order,
            'token' => $order->payment_link_token,
            'result' => 'success',
        ]);

        $failUrl = route('front.fawaterak.callback', [
            'order' => $order,
            'token' => $order->payment_link_token,
            'result' => 'failed',
        ]);

        $payload = [
            'payment_method_id' => $paymentId,
            'cartTotal'         => number_format((float) $order->total_amount, 2, '.', ''),
            'currency'          => 'EGP',
            'cartId'            => $order->order_number . '-' . time(),
            'redirectOption'    => true, // forces Fawaterak to return redirectTo for ALL payment methods
            'customer'          => [
                'first_name' => $firstName,
                'last_name'  => $lastName,
                'email'      => $email,
                'phone'      => $phone,
                'address'    => 'NA',
            ],
            'redirectionUrls'   => [
                'successUrl' => $successUrl,
                'failUrl'    => $failUrl,
                'pendingUrl' => $failUrl,
            ],
            'cartItems' => [
                [
                    'name'     => 'Order #' . $order->order_number,
                    'price'    => number_format((float) $order->total_amount, 2, '.', ''),
                    'quantity' => '1',
                ],
            ],
        ];

        $response = Http::baseUrl($this->apiBaseUrl($account))
            ->timeout(20)
            ->withToken($apiKey)
            ->withHeaders([
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->post('invoiceInitPay', $payload);

        if (! $response->successful()) {
            $raw = (string) $response->body();
            Log::error('Fawaterak invoiceInitPay failed.', [
                'order_id' => $order->id,
                'status'   => $response->status(),
                'response' => $raw,
            ]);
            throw new RuntimeException($raw);
        }

        $json = $response->json();

        if (is_array($json) && strtolower((string) data_get($json, 'status', '')) === 'error') {
            $apiError = $this->extractApiErrorMessage($json);
            Log::error('Fawaterak invoiceInitPay returned error.', [
                'order_id' => $order->id,
                'response' => $json,
            ]);
            throw new RuntimeException($apiError ?: 'Unable to initialize Fawaterak payment.');
        }

        $redirectUrl = trim((string) (
            data_get($json, 'data.payment_data.redirectTo') ?:
            data_get($json, 'data.payment_data.redirect_to') ?:
            data_get($json, 'data.payment_data.redirectUrl') ?:
            data_get($json, 'data.redirectTo') ?:
            data_get($json, 'data.url') ?:
            ''
        ));

        if ($redirectUrl === '') {
            Log::error('Fawaterak checkout URL missing.', [
                'order_id' => $order->id,
                'response' => $json,
            ]);
            throw new RuntimeException('Fawaterak did not return a checkout URL.');
        }

        return [
            'url' => $redirectUrl,
            'transaction_id' => $this->extractTransactionId($json),
            'invoice_key' => (string) (data_get($json, 'data.invoice_key') ?: ''),
            'transaction_url' => $this->extractTransactionUrl($json),
            'provider_payload' => $json,
        ];
    }

    /**
     * Server-to-server lookup of an invoice. Used to confirm a payment instead of trusting the browser redirect.
     *
     * @return array<string, mixed>
     */
    public function inquireInvoice(?PaymentMethod $method, string $invoiceId, ?\App\Models\IntegrationAccount $account = null): array
    {
        PaymentEnvironment::assertLiveGatewaysAllowed('fawaterak');

        $config = is_array($method?->config) ? $method->config : [];
        $apiKey = $account ? trim((string) $account->secret('api_key')) : trim((string) ($config['api_key'] ?? config('services.fawaterak.api_key', '')));

        if ($apiKey === '') {
            throw new RuntimeException('Fawaterak API key is not configured.');
        }

        $path = str_replace('{id}', rawurlencode($invoiceId), (string) config('payments.fawaterak.invoice_status_path'));

        return (array) Http::baseUrl($this->apiBaseUrl($account))
            ->timeout(20)
            ->withToken($apiKey)
            // Fawaterak rejects even a GET without a JSON content-type (HTTP 400 "content-type field is required").
            ->withHeaders(['Accept' => 'application/json', 'Content-Type' => 'application/json'])
            ->get($path)
            ->throw()
            ->json();
    }

    private function extractTransactionId(array $payload): ?string
    {
        $candidates = [
            data_get($payload, 'data.invoice_id'),
            data_get($payload, 'data.id'),
            data_get($payload, 'data.payment_data.invoice_id'),
            data_get($payload, 'data.payment_data.payment_id'),
            data_get($payload, 'data.payment_data.transaction_id'),
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function extractTransactionUrl(array $payload): ?string
    {
        $candidates = [
            data_get($payload, 'data.payment_data.redirectTo'),
            data_get($payload, 'data.payment_data.redirect_to'),
            data_get($payload, 'data.payment_data.redirectUrl'),
            data_get($payload, 'data.redirectTo'),
            data_get($payload, 'data.url'),
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_URL)) {
                return $value;
            }
        }

        return null;
    }

    private function extractApiErrorMessage(array $json): string
    {
        $candidates = [
            data_get($json, 'message'),
            data_get($json, 'error'),
            data_get($json, 'data.message'),
            data_get($json, 'data.error'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
            if (is_array($candidate)) {
                $flat = [];
                array_walk_recursive($candidate, function ($value) use (&$flat) {
                    if (is_scalar($value) && trim((string) $value) !== '') {
                        $flat[] = trim((string) $value);
                    }
                });
                if ($flat !== []) {
                    return implode(' | ', $flat);
                }
            }
        }

        return '';
    }

    private function apiBaseUrl(?\App\Models\IntegrationAccount $account = null): string
    {
        $base = rtrim((string) ($account?->field('api_url') ?: config('services.fawaterak.api_url', 'https://app.fawaterk.com/api/v2')), '/');

        if (! str_contains(strtolower($base), '/api/v2')) {
            $base .= '/api/v2';
        }

        return $base;
    }
}
