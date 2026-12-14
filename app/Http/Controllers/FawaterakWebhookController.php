<?php

namespace App\Http\Controllers;

use App\Models\PaymentAttempt;
use App\Services\Fawaterak\FawaterakV3Credentials;
use App\Services\Payments\PaymentService;
use App\Services\Payments\Webhooks\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Fawaterak webhooks. One endpoint serves both API generations during the v2 -> v3 migration; the payload shape tells them apart
 * and every notification is matched ONLY to an attempt of the same API version (v3 attempts are keyed by intent_key, v2 by invoice id).
 *
 * v2 (fawaterak-api.readme.io/reference/web-hook):
 *  - paid:   hashKey = HMAC-SHA256("InvoiceId=..&InvoiceKey=..&PaymentMethod=..", vendor key); the hash does NOT cover status or amount.
 *  - failed: documented sample has no hashKey => informational, unauthenticated.   - refund: no hash.
 * v3 (app.fawaterk.com/documentation, "Webhooks"):
 *  - paid / pending: transactionHashKey = HMAC-SHA256("TransactionId=..&TransactionKey=..&PaymentMethod=..", vendor API key); status paid|pending.
 *    The spec names ONE key for every webhook type ("your_vendor_api_key"): the account's `v3_webhook_key`, else its API key. Never both.
 *  - failed:         hashKey, same string to sign.   - cancel: hashKey over "referenceId=..&PaymentMethod=..".
 *  - refund:         hashKey over "transactionId=..&amount=..&currency=..".
 *
 * In BOTH versions a webhook is only a trigger: "paid" is decided by PaymentService::settle() after a server-to-server inquiry
 * (which also checks amount, currency and ownership), so a forged, replayed or out-of-order notification cannot mark anything paid.
 */
class FawaterakWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookService $webhooks, PaymentService $payments)
    {
        $p = (array) $request->json()->all() ?: $request->all();

        $v3Key = trim((string) ($p['transaction_key'] ?? $p['transactionKey'] ?? ''));
        $v3Status = strtolower(trim((string) ($p['status'] ?? '')));
        $isV3 = $v3Key !== '' && ! isset($p['invoice_id'], $p['invoice_key']);

        $type = match (true) {
            // ---- v3 shapes (a transaction_key / transactionKey is present)
            $isV3 && isset($p['transaction_key']) && $v3Status === 'paid' => 'payment.succeeded',
            $isV3 && isset($p['transaction_key']) && $v3Status === 'pending' => 'payment.pending',
            $isV3 && isset($p['transaction_key']) && $v3Status === '' && (isset($p['errorMessage']) || isset($p['hashKey'])) => 'payment.failed',
            $isV3 && isset($p['transactionKey'], $p['referenceId']) && in_array(strtoupper((string) ($p['status'] ?? '')), ['EXPIRED', 'CANCELED'], true) => 'payment.cancelled',
            // ---- v2 shapes
            isset($p['invoice_status']) && strtolower((string) $p['invoice_status']) === 'paid' => 'payment.succeeded',
            isset($p['errorMessage']) || isset($p['response']['gatewayCode']) => 'payment.failed',
            isset($p['referenceId'], $p['status']) && strtoupper((string) $p['status']) === 'EXPIRED' => 'payment.cancelled',
            isset($p['transactionId'], $p['status'], $p['amount']) && ! isset($p['invoice_id']) => 'refund', // any status: the handler decides
            default => 'unknown',
        };

        // ---- Find OUR attempt by the exact ids we stored; nothing is matched by amount or e-mail. v3 and v2 id spaces never mix.
        $attempt = null;
        if ($isV3) {
            $attempt = PaymentAttempt::query()->where('provider', 'fawaterak')->where('api_version', 'v3')->where('transaction_id', $v3Key)->first();
        } elseif ($type === 'refund' && filled($p['transactionId'] ?? null)) {
            // A v3 refund names Fawaterk's numeric transaction id, which we store on the v3 attempt once it is paid.
            $attempt = PaymentAttempt::query()->where('provider', 'fawaterak')->where('api_version', 'v3')->where('provider_order_id', (string) $p['transactionId'])->first();
            $isV3 = $attempt !== null;
        }

        if (! $isV3) {
            $ids = array_values(array_filter([(string) ($p['invoice_id'] ?? ''), (string) ($p['transactionId'] ?? ''), (string) ($p['transactionKey'] ?? '')]));
            $refs = array_values(array_filter([(string) ($p['referenceNumber'] ?? ''), (string) ($p['referenceId'] ?? '')]));
            $attempt = PaymentAttempt::query()->where('provider', 'fawaterak')->where(fn ($q) => $q->whereNull('api_version')->orWhere('api_version', 'v2'))
                ->where(fn ($q) => $q->when($ids, fn ($w) => $w->whereIn('transaction_id', $ids))->when($refs, fn ($w) => $w->orWhereIn('provider_reference', $refs)))
                ->orderByDesc('id')->first();
        }
        $account = $attempt?->integration_account_id ? $attempt->integrationAccount : null;

        // ---- Authenticate
        if ($isV3) {
            // Bound to the merchant account that CREATED the matched attempt (its own host, client and signing key): a webhook can never be
            // verified against another merchant's or another environment's key. Exactly one key; no alternatives.
            $key = $attempt ? (string) app(\App\Services\FawaterakService::class)->v3CredentialsForAttempt($attempt)->webhookKey : '';
            $received = (string) ($p['transactionHashKey'] ?? $p['hashKey'] ?? '');
            $expected = match ($type) {
                'payment.succeeded', 'payment.pending', 'payment.failed' => 'TransactionId='.($p['transaction_id'] ?? '').'&TransactionKey='.($p['transaction_key'] ?? '').'&PaymentMethod='.($p['payment_method'] ?? ''),
                'payment.cancelled' => 'referenceId='.($p['referenceId'] ?? '').'&PaymentMethod='.($p['paymentMethod'] ?? ''),
                'refund' => 'transactionId='.($p['transactionId'] ?? '').'&amount='.($p['amount'] ?? '').'&currency='.($p['currency'] ?? ''),
                default => null,
            };
            $signature = match (true) {
                $expected === null => 'unsupported',
                $key === '' => 'unverifiable',    // unknown attempt, or no signing key stored for its account
                $received === '' => 'missing',
                default => hash_equals(hash_hmac('sha256', $expected, $key), strtolower($received)) ? 'valid' : 'invalid',
            };
            $hasKey = $key !== '';
        } else {
            $vendorKey = (string) ($account?->secret('vendor_key') ?? '');
            $received = (string) ($p['hashKey'] ?? '');
            $expected = match ($type) {
                'payment.succeeded' => 'InvoiceId='.($p['invoice_id'] ?? '').'&InvoiceKey='.($p['invoice_key'] ?? '').'&PaymentMethod='.($p['payment_method'] ?? ''),
                'payment.cancelled' => 'referenceId='.($p['referenceId'] ?? '').'&PaymentMethod='.($p['paymentMethod'] ?? ''),
                default => null,
            };
            $signature = match (true) {
                $expected === null => 'unsupported',      // the provider documents no hash for this event type
                $vendorKey === '' => 'unverifiable',      // no vendor key stored for this account
                $received === '' => 'missing',
                default => hash_equals(hash_hmac('sha256', $expected, $vendorKey), strtolower($received)) ? 'valid' : 'invalid',
            };
            $hasKey = $vendorKey !== '';
        }

        $tx = (string) ($isV3 && $type !== 'refund' ? ($p['transaction_key'] ?? $p['transactionKey'] ?? '') : ($p['invoice_id'] ?? $p['transactionId'] ?? $p['referenceId'] ?? ''));
        [$event] = $webhooks->record('fawaterak', $type, [$tx, $type, $p['amount'] ?? $p['paidAmount'] ?? '', $p['invoice_status'] ?? $p['status'] ?? '', $p['currency'] ?? $p['paidCurrency'] ?? '', $p['approvedAt'] ?? ''], $tx ?: null, $signature, $p, $account, $attempt);

        if ($attempt && ! empty($p['referenceNumber']) && blank($attempt->provider_reference) && $signature !== 'invalid') {
            PaymentAttempt::query()->whereKey($attempt->id)->update(['provider_reference' => mb_substr((string) $p['referenceNumber'], 0, 250)]);
        }

        // v3: anything that is not provably signed by the account's own key is refused (no status change, nothing triggered).
        $v3Unproven = $isV3 && $expected !== null && $signature !== 'valid' && $attempt !== null;

        if ($signature === 'invalid' || $v3Unproven || $signature === 'missing' && $expected !== null && $hasKey) {
            Log::warning('Fawaterak webhook rejected: bad signature.', ['type' => $type, 'api' => $isV3 ? 'v3' : 'v2']);
            $webhooks->finish($event, 'failed', 'Invalid or missing signature');

            return response()->json(['received' => false], 403);
        }

        // A valid v3 signature proves URL + key + routing for this account: that is readiness rung 4.
        if ($isV3 && $signature === 'valid' && $account) {
            try {
                app(\App\Services\Fawaterak\FawaterakV3Readiness::class)->mark($account, 'webhook', 'valid '.$type);
            } catch (\Throwable $e) {
                Log::debug('Could not record the webhook readiness step.', ['error' => class_basename($e)]);
            }
        }

        if (! $attempt && $type !== 'refund') {
            $webhooks->finish($event, 'needs_review', 'No payment attempt matches the ids in this event.');

            return response()->json(['received' => true, 'matched' => false]);
        }

        // Every type goes through the same gate: payment events only trigger an inquiry; refund events go to the refund module.
        $outcome = $webhooks->retry($event->fresh());

        return response()->json(['received' => true, 'authenticated' => $signature === 'valid', 'outcome' => $outcome]);
    }
}
