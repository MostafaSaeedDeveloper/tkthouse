<?php

namespace App\Services\Payments\Gateways;

use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\PaymentMethod;
use App\Services\Fawaterak\FawaterakV3Client;
use App\Services\Fawaterak\FawaterakV3Exception;
use App\Services\FawaterakService;
use App\Services\Payments\GatewayResult;
use App\Services\Payments\PaymentGateway;
use App\Support\PaymentEnvironment;
use Illuminate\Support\Facades\Log;

/**
 * Fawaterak (Fawaterk). Two API versions live side by side during the v2 -> v3 migration, and every payment attempt is bound to the
 * version that created it (payment_attempts.api_version; NULL = created before v3 existed = v2):
 *
 *  v2  GET /api/v2/getInvoiceData/{invoice_id}, Bearer vendor API key; data.invoice_id / total / currency / paid / paid_at.
 *  v3  POST /api/v3/getTransactionData {intent_key}, OAuth Bearer token; data.intent_key / transaction_id / paid / total / currency.
 *
 * New payments use the version selected by the merchant account (or FAWATERAK_API_VERSION); inquiries always use the attempt's own
 * version, so switching the setting (or rolling it back) never moves an in-flight payment between APIs. Nothing is ever marked
 * paid without that server-to-server answer; anything unconfirmed stays pending. In production the gateway stays OFF until
 * PAYMENTS_FAWATERAK_VERIFIED=true (set only after a sandbox run).
 */
class FawaterakGateway implements PaymentGateway
{
    public function __construct(private readonly FawaterakService $fawaterak, private readonly ?FawaterakV3Client $v3 = null)
    {
    }

    private function v3(): FawaterakV3Client
    {
        return $this->v3 ?? app(FawaterakV3Client::class);
    }

    public function provider(): string
    {
        return 'fawaterak';
    }

    public function isConfigured(PaymentMethod $method, ?\App\Models\IntegrationAccount $account = null): bool
    {
        if (! PaymentEnvironment::fawaterakAllowed()) {
            return false;
        }

        if ($account) {
            if ($account->provider !== 'fawaterak') {
                return false;
            }
            $version = $this->fawaterak->apiVersionForNewPayments($account, $method);
            if ($version === null) {
                return false; // retired / not approved / switched off: unavailable, never another API
            }
            if ($version === 'v3') {
                // v3: OAuth credentials are required; a payment method id is optional (without one the customer picks on the hosted page).
                return $this->fawaterak->v3Credentials($account)->isComplete();
            }

            return filled($account->secret('api_key'))
                && (int) preg_replace('/[^0-9]/', '', (string) $account->field($account->methodField($method->code))) > 0;
        }

        $version = $this->fawaterak->apiVersionForNewPayments(null, $method);
        if ($version === null) {
            return false; // includes: v3 credentials of this method's own Fawaterk account are missing
        }
        if ($version === 'v3') {
            return true;
        }

        $config = is_array($method->config) ? $method->config : [];

        return filled($config['api_key'] ?? config('services.fawaterak.api_key'))
            && (int) preg_replace('/[^0-9]/', '', (string) ($config['provider_key'] ?? '')) > 0;
    }

    public function initiate(Order $order, PaymentMethod $method, PaymentAttempt $attempt): array
    {
        if (! PaymentEnvironment::fawaterakAllowed()) {
            throw new \RuntimeException('Fawaterak is not enabled in this environment.');
        }

        $version = $this->fawaterak->apiVersionForNewPayments($attempt->integrationAccount, $method);
        if ($version === null) {
            // Never fall back to the other API: the customer sees a safe message, other gateways stay available.
            throw new \RuntimeException('Fawaterk is temporarily unavailable. Please choose another payment method.');
        }

        if ($version === 'v3') {
            $data = $this->fawaterak->createCheckoutDataV3($order->loadMissing('customer'), $attempt, $attempt->integrationAccount, $method);

            return [
                'url' => (string) $data['url'],
                'transaction_id' => (string) $data['transaction_id'], // the intent_key
                'reference' => null,
                'provider_order_id' => null, // Fawaterk's numeric transaction id only exists once the customer has paid
                'api_version' => 'v3',
            ];
        }

        $data = $this->fawaterak->createCheckoutData($order->loadMissing('customer'), $attempt->integrationAccount, $method);

        // Without the invoice id the payment could never be verified later, so refuse to open it.
        if (blank($data['transaction_id'] ?? null)) {
            throw new \RuntimeException('Fawaterak did not return an invoice id, so the payment cannot be verified.');
        }

        return [
            'url' => (string) ($data['url'] ?? ''),
            'transaction_id' => (string) $data['transaction_id'],
            'reference' => null,
            'provider_order_id' => (string) ($data['invoice_key'] ?? ''),
            'api_version' => 'v2',
        ];
    }

    public function inquire(PaymentAttempt $attempt, ?string $hintTransactionId = null): GatewayResult
    {
        if (! PaymentEnvironment::fawaterakAllowed()) {
            return GatewayResult::unknown('Fawaterak is not enabled in this environment.');
        }

        // Only the invoice id stored when the payment was opened counts. A browser-supplied id is never used,
        // so a customer cannot point an order at somebody else's paid invoice.
        $invoiceId = $attempt->transaction_id;
        if (! $invoiceId) {
            return new GatewayResult(GatewayResult::PENDING, message: 'No invoice id stored for this attempt.');
        }

        // Bound attempts are verified with their own account only (see PaymobGateway::inquire).
        $account = $attempt->integration_account_id ? $attempt->integrationAccount : null;

        if ($attempt->fawaterakApiVersion() === 'v3') {
            return $this->inquireV3($attempt, (string) $invoiceId, $account);
        }

        $method = PaymentMethod::query()->where('code', (string) $attempt->method_code)->where('provider', 'fawaterak')->first();
        if (! $method && ! $account) {
            return GatewayResult::unknown('Fawaterak payment method not found.');
        }

        try {
            $json = $this->fawaterak->inquireInvoice($method, (string) $invoiceId, $account);
        } catch (\Throwable $e) {
            Log::warning('Fawaterak inquiry failed.', ['attempt_id' => $attempt->id, 'error' => $e->getMessage()]);

            return GatewayResult::unknown($e->getMessage());
        }

        if (strtolower((string) data_get($json, 'status')) !== 'success') {
            return new GatewayResult(GatewayResult::UNKNOWN, message: 'Unexpected Fawaterak response status.', raw: (array) $json);
        }

        // The response must describe the very invoice we asked about.
        if ((string) data_get($json, 'data.invoice_id') !== (string) $invoiceId) {
            return new GatewayResult(GatewayResult::UNKNOWN, message: 'Fawaterak returned a different invoice.', raw: (array) $json);
        }

        $paid = in_array(data_get($json, 'data.paid'), [1, '1', true], true) && filled(data_get($json, 'data.paid_at'));
        $total = data_get($json, 'data.total');
        $currency = data_get($json, 'data.currency');

        return new GatewayResult(
            status: $paid ? GatewayResult::PAID : GatewayResult::PENDING,
            transactionId: (string) $invoiceId,
            amount: is_numeric($total) ? (float) $total : null,
            currency: is_string($currency) && $currency !== '' ? $currency : null,
            reference: null,
            raw: $json,
        );
    }

    /**
     * v3 verification. The attempt is keyed by the intent_key we stored at creation. "Paid" requires Fawaterk's own answer to say
     * paid = 1 AND a persisted numeric transaction (transaction_id > 0, which exists only once a payment really ran); the answer must
     * describe our intent and (when echoed) our attempt reference. Everything else is PENDING or UNKNOWN: this API documents no
     * definitive "failed" value in getTransactionData, so a failure is never inferred here (failed/cancel webhooks are recorded only).
     */
    private function inquireV3(PaymentAttempt $attempt, string $intentKey, ?\App\Models\IntegrationAccount $account): GatewayResult
    {
        $creds = $this->fawaterak->v3CredentialsForAttempt($attempt); // the Fawaterk account that created it, never another one

        try {
            $data = $this->v3()->transactionData($creds, $intentKey);
        } catch (FawaterakV3Exception $e) {
            Log::warning('Fawaterk v3 inquiry failed.', ['attempt_id' => $attempt->id, 'http' => $e->httpStatus, 'error' => $e->getMessage()]);

            return GatewayResult::unknown($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('Fawaterk v3 inquiry failed.', ['attempt_id' => $attempt->id, 'error' => class_basename($e)]);

            return GatewayResult::unknown('Fawaterk could not be checked ('.class_basename($e).').');
        }

        if ($data === null) {
            return GatewayResult::unknown('Fawaterk does not know this transaction (intent not found).');
        }

        $summary = ['status' => 'success', 'data' => [
            'invoice_id' => (string) ($data['intent_key'] ?? ''), 'paid' => $data['paid'] ?? null, 'paid_at' => $data['paid_at'] ?? null,
            'total' => $data['total'] ?? null, 'currency' => $data['currency'] ?? null, 'status_text' => $data['status_text'] ?? null, 'transaction_id' => $data['transaction_id'] ?? null,
            // Evidence only, NEVER used to decide "paid": the spec does not say whether `total` includes a customer-borne commission.
            'commission' => $data['commission'] ?? null,
            'financial_breakdown' => is_array($data['financial_breakdown'] ?? null) ? array_intersect_key($data['financial_breakdown'], array_flip(['original_amount', 'original_currency', 'fees', 'fees_currency', 'settlement_amount', 'settlement_currency'])) : null,
        ]];

        // The response must describe the very intent we asked about, and (when echoed back) the very attempt that created it.
        if (! hash_equals(strtolower($intentKey), strtolower((string) ($data['intent_key'] ?? '')))) {
            return new GatewayResult(GatewayResult::UNKNOWN, message: 'Fawaterk returned a different transaction.', raw: $summary);
        }
        $payload = $data['pay_load'] ?? null;
        $payload = is_string($payload) ? (json_decode($payload, true) ?: []) : (is_array($payload) ? $payload : []);
        if (isset($payload['attempt']) && (string) $payload['attempt'] !== (string) $attempt->internal_reference) {
            return new GatewayResult(GatewayResult::UNKNOWN, message: 'Fawaterk transaction belongs to a different payment attempt.', raw: $summary);
        }

        $numericId = $data['transaction_id'] ?? null;
        $paid = in_array($data['paid'] ?? null, [1, '1', true], true) && is_numeric($numericId) && (int) $numericId > 0;
        $total = $data['total'] ?? null;
        $currency = $data['currency'] ?? null;

        return new GatewayResult(
            status: $paid ? GatewayResult::PAID : GatewayResult::PENDING,
            transactionId: $intentKey,
            amount: is_numeric($total) ? (float) $total : null,
            currency: is_string($currency) && $currency !== '' ? $currency : null,
            reference: null,
            raw: $summary,
            providerOrderId: $paid ? (string) (int) $numericId : null,
        );
    }
}
