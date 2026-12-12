<?php

namespace App\Services\Payments\Refunds;

use App\Models\PaymentAttempt;
use App\Models\PaymentRefund;
use App\Services\Fawaterak\FawaterakV3Client;
use App\Services\Fawaterak\FawaterakV3Credentials;
use App\Services\Fawaterak\FawaterakV3Exception;
use App\Support\PaymentEnvironment;

/**
 * Fawaterk API v3 refunds (official reference "Refund APIs"): POST /api/v3/refund/create {refund_type, refund_id, reason, refundable_amount, comment}.
 *  - refund_type 3 = integration transaction; refund_id = the numeric transactions.id (stored as provider_order_id when the payment was confirmed).
 *  - partial refunds are supported (amount >= 1, never above the remaining balance).
 *  - the answer is only {"status":"success","message":"Refunded successfully"}: it carries no refund id and does NOT prove money moved, so it is
 *    always ACCEPTED, never SUCCEEDED. Completion needs separate evidence (see inquire()).
 * Payments created through API v2 have no documented refund API and stay on the manual / external workflow (unsupportedReason()).
 */
class FawaterakRefundGateway implements RefundGateway
{
    private const REFUND_TYPE_INTEGRATION_TRANSACTION = 3;

    public function __construct(private readonly FawaterakV3Client $v3)
    {
    }

    public function provider(): string
    {
        return 'fawaterak';
    }

    public function unsupportedReason(PaymentAttempt $attempt): ?string
    {
        $account = $attempt->integration_account_id ? $attempt->integrationAccount : null;
        $creds = FawaterakV3Credentials::forAccount($account);

        return match (true) {
            $attempt->fawaterakApiVersion() !== 'v3' => 'This payment was made through Fawaterk API v2, which has no documented refund API.',
            ! $account => 'This payment was made before merchant accounts existed (legacy configuration); its refund API credentials are not stored.',
            $account->archived_at !== null => 'The merchant account is archived.',
            ! $account->enabled => 'The merchant account is disabled; enable it again to refund through the API.',
            ! $creds->isComplete() => 'The merchant account has no complete Fawaterk v3 OAuth credentials (client ID / secret).',
            $account->refund_enabled_at === null => 'Refunds are not yet confirmed for this merchant account (sandbox verification pending).',
            ! config('payments.refunds.live_api_enabled') => 'Provider refund APIs are switched off in this environment (PAYMENTS_REFUNDS_LIVE).',
            ! PaymentEnvironment::fawaterakAllowed() => 'Fawaterak is not enabled in this environment.',
            ! ctype_digit((string) $attempt->provider_order_id) || (int) $attempt->provider_order_id <= 0 => 'The Fawaterk numeric transaction id of this payment is not stored.',
            default => null,
        };
    }

    public function supportsVoid(PaymentAttempt $attempt): bool
    {
        return false; // /api/v3/payment/void exists only for authorized (auth-and-capture) payments, which this application does not create
    }

    public function refund(PaymentRefund $refund, PaymentAttempt $attempt): RefundOutcome
    {
        if ($refund->type === 'void') {
            return new RefundOutcome(RefundOutcome::REJECTED, null, 'Fawaterk v3 void is not used by this application.');
        }
        $amount = $refund->amount_minor / 100;
        if ($amount < 1) {
            return new RefundOutcome(RefundOutcome::REJECTED, null, 'Fawaterk v3 accepts refunds of at least 1.00 EGP only; record this refund manually.');
        }

        $creds = FawaterakV3Credentials::forAccount($attempt->integrationAccount);

        try {
            $reasons = $this->v3->refundReasons($creds);
        } catch (FawaterakV3Exception $e) {
            // Nothing was created yet, so a failure here is safe to report as "not sent".
            return new RefundOutcome($e->definitive ? RefundOutcome::REJECTED : RefundOutcome::UNKNOWN, null, mb_substr($e->getMessage(), 0, 180));
        }
        // The API only accepts one of its own reason strings; the staff's free-text reason goes into the comment.
        $reason = collect($reasons)->first(fn ($r) => strcasecmp($r, 'Other') === 0);
        if ($reason === null) {
            return new RefundOutcome(RefundOutcome::REJECTED, null, 'Fawaterk offers no generic refund reason ("Other"); record this refund manually.');
        }

        try {
            $json = $this->v3->createRefund($creds, self::REFUND_TYPE_INTEGRATION_TRANSACTION, (int) $attempt->provider_order_id, $reason, $amount, mb_substr('TKT '.$refund->internal_reference.': '.$refund->reason, 0, 250));
        } catch (FawaterakV3Exception $e) {
            // 4xx other than 401/429 is a definitive refusal; a timeout / 5xx / 429 / 401 may or may not have been processed.
            return new RefundOutcome($e->definitive ? RefundOutcome::REJECTED : RefundOutcome::UNKNOWN, null, mb_substr($e->getMessage(), 0, 180), ['http' => $e->httpStatus]);
        }

        if (strtolower((string) ($json['status'] ?? '')) !== 'success') {
            return new RefundOutcome(RefundOutcome::UNKNOWN, null, 'Fawaterk answered the refund request in an unexpected way; check the Fawaterk dashboard.');
        }

        return new RefundOutcome(RefundOutcome::ACCEPTED, null, 'Refund request accepted by Fawaterk; awaiting approval and confirmation.');
    }

    public function inquire(PaymentRefund $refund, PaymentAttempt $attempt): RefundOutcome
    {
        // 1) The only documented completion signal is the signed "refund approved" webhook, recorded on the refund by RefundEventHandler.
        //    It completes the refund only when the operator has confirmed (sandbox) that approval means the money was returned.
        $approval = data_get($refund->meta, 'provider_approval');
        if (is_array($approval) && config('payments.fawaterak.v3.refund_approval_completes')
            && (int) ($approval['amount_minor'] ?? -1) === (int) $refund->amount_minor && strtoupper((string) ($approval['currency'] ?? '')) === strtoupper((string) $refund->currency)) {
            return new RefundOutcome(RefundOutcome::SUCCEEDED, null, 'Refund approved by Fawaterk (signed webhook).', ['source' => 'signed_refund_webhook', 'event_id' => $approval['event_id'] ?? null]);
        }

        // 2) Otherwise list our refund requests: a matching one is evidence that it exists and what state Fawaterk reports. The textual
        //    statuses are not documented beyond the example "pending", so nothing here ever completes or fails a refund.
        try {
            $creds = FawaterakV3Credentials::forAccount($attempt->integrationAccount);
            $page = $this->v3->refundIndex($creds);
            $items = (array) data_get($page, 'data.data', data_get($page, 'data', []));
            $match = collect($items)->first(fn ($i) => is_array($i)
                && (int) ($i['refundable_id'] ?? 0) === (int) $attempt->provider_order_id
                && (int) round(((float) ($i['refundable_amount'] ?? 0)) * 100) === (int) $refund->amount_minor);
        } catch (\Throwable $e) {
            return new RefundOutcome(RefundOutcome::UNKNOWN, null, 'Fawaterk could not be reached ('.class_basename($e).').');
        }

        if (is_array($match)) {
            return new RefundOutcome(RefundOutcome::PENDING, isset($match['id']) ? (string) $match['id'] : null, 'Fawaterk lists this refund request (status "'.mb_substr((string) ($match['status'] ?? '?'), 0, 30).'"); not confirmed yet.', ['source' => 'refund_index']);
        }

        return new RefundOutcome(RefundOutcome::UNKNOWN, null, 'No matching refund request found on the first page of Fawaterk refund requests; check the Fawaterk dashboard.');
    }
}
