<?php

namespace App\Services\Fawaterak;

use App\Models\IntegrationAccount;
use App\Models\PaymentAttempt;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The evidence ladder that must be climbed before NEW payments may use Fawaterk v3 for a merchant account. Each rung is a separate fact;
 * a successful OAuth test is rung 2 of 8 and never makes the gateway production-ready on its own.
 *
 *  1 credentials   live: client id/secret/https fawaterk.com host/webhook signing key are stored
 *  2 oauth         recorded by "Test connection" (a token was really issued)
 *  3 methods       recorded by "Test connection" (getTrPaymentmethods answered)
 *  4 webhook       recorded the first time a v3 webhook for THIS account carries a VALID signature (proves URL, key and routing)
 *  5 sandbox_payment    derived: a real v3 attempt of the sandbox evidence account was confirmed PAID by server-side inquiry
 *  6 sandbox_settlement derived: that payment's order is paid and its tickets exist
 *  7 refund        informational: refunds stay manual / API-disabled until their own sign-off; NOT required for activation
 *  8 approved      explicit administrator approval (needs 1-6), bound to the credentials it was granted for
 *
 * Everything recorded is bound to a fingerprint of (host, client id, client secret, signing key): changing any of them silently
 * resets the ladder. Storage is the account's own `config.v3_readiness` JSON (no migration; excluded from the credential fingerprint).
 */
class FawaterakV3Readiness
{
    public const STEPS = ['credentials', 'oauth', 'methods', 'webhook', 'sandbox_payment', 'sandbox_settlement', 'refund', 'approved'];

    public const REQUIRED_FOR_APPROVAL = ['credentials', 'oauth', 'methods', 'webhook', 'sandbox_payment', 'sandbox_settlement'];

    private function creds(IntegrationAccount $a): FawaterakV3Credentials
    {
        return FawaterakV3Credentials::forAccount($a);
    }

    /** @return array{fp?: string, steps?: array, approved?: array, evidence_account_id?: int} the record, or [] if stale/absent */
    private function record(IntegrationAccount $a): array
    {
        $r = $a->config['v3_readiness'] ?? null;

        return is_array($r) && hash_equals((string) ($r['fp'] ?? ''), $this->creds($a)->readinessFingerprint()) ? $r : [];
    }

    private function write(IntegrationAccount $a, array $r): void
    {
        $r['fp'] = $this->creds($a)->readinessFingerprint();
        $config = $a->config ?? [];
        $config['v3_readiness'] = $r;
        $a->forceFill(['config' => $config])->saveQuietly(); // credential_fingerprint deliberately untouched
        app(\App\Integrations\IntegrationManager::class)->flush();
    }

    public function mark(IntegrationAccount $a, string $step, ?string $note = null, ?User $by = null): void
    {
        if (! in_array($step, ['oauth', 'methods', 'webhook'], true)) {
            throw new \InvalidArgumentException('Only oauth, methods and webhook are recorded automatically.');
        }
        $r = $this->record($a);
        if (isset($r['steps'][$step])) {
            return;
        }
        $r['steps'][$step] = ['at' => now()->toIso8601String(), 'by' => $by?->id, 'note' => $note ? mb_substr($note, 0, 200) : null];
        $this->write($a, $r);
    }

    /** @return array<string, array{done: bool, required: bool, at: ?string, detail: string}> */
    public function status(IntegrationAccount $a): array
    {
        $r = $this->record($a);
        $creds = $this->creds($a);
        $evidence = $this->evidenceAccount($a, $r);
        $payment = $evidence ? $this->paidAttemptOf($evidence) : null;
        $settled = $payment && $payment->order && $payment->order->status === 'paid' && $payment->order->tickets()->exists();
        $fmt = fn (string $k) => $r['steps'][$k]['at'] ?? null;
        // A production account cannot receive a signed webhook before it may take a payment, so for it the webhook rung is: the operator confirmed the
        // URL in the Fawaterk dashboard (webhook_configured_at) AND the sandbox evidence account already received a validly signed one.
        $webhook = isset($r['steps']['webhook'])
            || ($a->environment !== 'sandbox' && $a->webhook_configured_at !== null && $evidence && isset($this->record($evidence)['steps']['webhook']));

        return [
            'credentials' => ['done' => $creds->isComplete() && filled($creds->webhookKey), 'required' => true, 'at' => null,
                'detail' => ! $creds->isComplete() ? 'OAuth client ID, client secret and an https fawaterk.com API URL are required.' : (blank($creds->webhookKey) ? 'No webhook signing key (vendor API key) is stored.' : 'Stored.')],
            'oauth' => ['done' => isset($r['steps']['oauth']), 'required' => true, 'at' => $fmt('oauth'), 'detail' => 'Run "Test connection": a token must really be issued.'],
            'methods' => ['done' => isset($r['steps']['methods']), 'required' => true, 'at' => $fmt('methods'), 'detail' => 'Run "Test connection": the payment-method list must answer.'],
            'webhook' => ['done' => $webhook, 'required' => true, 'at' => $fmt('webhook') ?? $a->webhook_configured_at?->toIso8601String(), 'detail' => 'Sandbox: recorded when a v3 webhook for the account arrives with a valid signature. Production: confirm the webhook URL in the Fawaterk dashboard ("mark as configured") after the sandbox evidence account received a valid one.'],
            'sandbox_payment' => ['done' => (bool) $payment, 'required' => true, 'at' => $payment?->paid_at?->toIso8601String(), 'detail' => $evidence ? 'A v3 payment of "'.$evidence->name.'" must be confirmed paid by server-side inquiry.' : 'No sandbox evidence account (select the sandbox account that ran the payment).'],
            'sandbox_settlement' => ['done' => (bool) $settled, 'required' => true, 'at' => $settled ? $payment->settled_at?->toIso8601String() : null, 'detail' => 'The order of that payment must be paid with its tickets issued.'],
            'refund' => ['done' => $a->refund_enabled_at !== null, 'required' => false, 'at' => $a->refund_enabled_at?->toIso8601String(), 'detail' => 'Not required: refunds stay on the manual workflow until separately signed off.'],
            'approved' => ['done' => isset($r['approved']), 'required' => true, 'at' => $r['approved']['at'] ?? null, 'detail' => 'An administrator must explicitly approve production use.'],
        ];
    }

    /** @return list<string> required rungs 1-6 still open */
    public function missing(IntegrationAccount $a): array
    {
        $s = $this->status($a);

        return array_values(array_filter(self::REQUIRED_FOR_APPROVAL, fn ($k) => ! $s[$k]['done']));
    }

    /** True only for an explicit approval that is still bound to the credentials it was granted for. */
    public function isApproved(IntegrationAccount $a): bool
    {
        return isset($this->record($a)['approved']);
    }

    public function approve(IntegrationAccount $a, string $note, ?User $by, ?IntegrationAccount $evidenceAccount = null): void
    {
        if ($a->provider !== 'fawaterak') {
            throw ValidationException::withMessages(['account' => 'Only Fawaterak accounts have a v3 approval.']);
        }
        if ($evidenceAccount) {
            if ($evidenceAccount->provider !== 'fawaterak' || $evidenceAccount->environment !== 'sandbox') {
                throw ValidationException::withMessages(['account' => 'The evidence account must be a Fawaterak SANDBOX account.']);
            }
            $r = $this->record($a);
            $r['evidence_account_id'] = $evidenceAccount->id;
            $this->write($a, $r);
        }
        if ($missing = $this->missing($a)) {
            throw ValidationException::withMessages(['account' => 'Not ready for approval. Missing: '.implode(', ', $missing).'.']);
        }
        $r = $this->record($a);
        $r['approved'] = ['at' => now()->toIso8601String(), 'by' => $by?->id, 'note' => mb_substr($note, 0, 300)];
        $this->write($a, $r);
        activity('settings')->causedBy($by)->performedOn($a)->withProperties(['provider' => 'fawaterak', 'environment' => $a->environment, 'note' => mb_substr($note, 0, 300)])->log('Fawaterk v3 approved for new payments');
    }

    public function revoke(IntegrationAccount $a, ?User $by, string $note = ''): void
    {
        $r = $this->record($a);
        unset($r['approved']);
        $this->write($a, $r);
        activity('settings')->causedBy($by)->performedOn($a)->withProperties(['provider' => 'fawaterak', 'note' => mb_substr($note, 0, 300)])->log('Fawaterk v3 approval revoked');
    }

    private function evidenceAccount(IntegrationAccount $a, array $r): ?IntegrationAccount
    {
        if ($a->environment === 'sandbox') {
            return $a;
        }
        $id = $r['evidence_account_id'] ?? null;

        return $id ? IntegrationAccount::query()->where('provider', 'fawaterak')->where('environment', 'sandbox')->find($id) : null;
    }

    /** A v3 attempt of that sandbox account that server-side verification confirmed PAID. */
    private function paidAttemptOf(IntegrationAccount $evidence): ?PaymentAttempt
    {
        return PaymentAttempt::query()->with('order')->where('provider', 'fawaterak')->where('api_version', 'v3')
            ->where('integration_account_id', $evidence->id)->where('status', PaymentAttempt::PAID)->whereNotNull('provider_order_id')
            ->orderByDesc('id')->first();
    }
}
