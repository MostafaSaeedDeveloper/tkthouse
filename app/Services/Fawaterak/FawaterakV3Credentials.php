<?php

namespace App\Services\Fawaterak;

use App\Models\IntegrationAccount;

/** Everything needed to talk to Fawaterk API v3 for one merchant. Built from the attempt's own integration account, or the legacy env config. */
final class FawaterakV3Credentials
{
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $baseUrl,
        /**
         * The ONE key that signs v3 webhooks. The official spec says every v3 webhook (paid, failed, cancel, refund) is HMAC-SHA256 keyed with
         * "your_vendor_api_key"; the OAuth client secret is never used for that. Account setting `v3_webhook_key` if filled, else the stored API key.
         * Exactly one key is ever tried: no alternatives are accepted (the v2-only "vendor key" is not a v3 signing key).
         */
        public readonly ?string $webhookKey = null,
    ) {
    }

    public static function forAccount(?IntegrationAccount $account): self
    {
        if ($account) {
            return new self(
                trim((string) $account->field('client_id')),
                trim((string) $account->secret('client_secret')),
                self::normalizeBase((string) $account->field('api_url')),
                self::nullIfBlank($account->secret('v3_webhook_key') ?? $account->secret('api_key')),
            );
        }

        return new self(
            trim((string) config('services.fawaterak.client_id')),
            trim((string) config('services.fawaterak.client_secret')),
            self::normalizeBase((string) config('services.fawaterak.v3_url')),
            self::nullIfBlank(config('services.fawaterak.v3_webhook_key') ?: config('services.fawaterak.api_key')),
        );
    }

    /**
     * Credentials of a payment method that is NOT bound to a merchant account (Settings -> Payment Methods). Several such methods may belong to
     * DIFFERENT Fawaterk accounts (each has its own API key), so v3 must use that method's own OAuth client:
     *  - the method stores a v3 client id + secret            -> those, signed with the method's own API key (Fawaterk's "HASH API key")
     *  - it stores none, and its API key is blank or the same as the server's FAWATERAK_API_KEY -> the server's .env v3 credentials
     *  - it stores none and belongs to another account         -> incomplete: v3 is unavailable for it rather than charging the wrong account
     */
    public static function forMethod(\App\Models\PaymentMethod $method): self
    {
        $cfg = is_array($method->config) ? $method->config : [];
        $client = trim((string) ($cfg['v3_client_id'] ?? ''));
        $secret = '';
        if (filled($cfg['v3_client_secret'] ?? null)) {
            try {
                $secret = trim(\Illuminate\Support\Facades\Crypt::decryptString((string) $cfg['v3_client_secret']));
            } catch (\Throwable) {
                $secret = ''; // undecryptable (APP_KEY changed): treated as missing
            }
        }
        $methodKey = self::nullIfBlank($cfg['api_key'] ?? null);

        if ($client !== '' || $secret !== '') {
            return new self($client, $secret, self::normalizeBase((string) config('services.fawaterak.v3_url')), self::nullIfBlank($cfg['v3_webhook_key'] ?? null) ?? $methodKey);
        }

        $serverKey = self::nullIfBlank(config('services.fawaterak.api_key'));
        if ($methodKey === null || ($serverKey !== null && hash_equals($serverKey, $methodKey))) {
            return self::forAccount(null);
        }

        return new self('', '', '', null);
    }

    public function isComplete(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '' && $this->baseUrl !== '';
    }

    /** Hash of everything a readiness verdict depends on (credentials, host, signing key). Never reversible. */
    public function readinessFingerprint(): string
    {
        return hash_hmac('sha256', implode('|', [$this->baseUrl, $this->clientId, $this->clientSecret, (string) $this->webhookKey]), (string) config('app.key'));
    }

    /** Stable id of this credential set for cache keys. Never reversible. */
    public function fingerprint(): string
    {
        return hash_hmac('sha256', $this->baseUrl.'|'.$this->clientId.'|'.$this->clientSecret, (string) config('app.key'));
    }

    /**
     * The configured API URL may be the old v2 address (https://app.fawaterk.com/api/v2) or a bare host; v3 uses the host only
     * (/oauth/token and /api/v3/*). Anything that is not an https fawaterk.com host is refused so credentials can never be sent elsewhere.
     */
    public static function normalizeBase(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            $url = (string) config('services.fawaterak.v3_url', 'https://app.fawaterk.com');
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || ! ($host === 'fawaterk.com' || str_ends_with($host, '.fawaterk.com')) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return '';
        }

        return 'https://'.$host;
    }

    private static function nullIfBlank(mixed $v): ?string
    {
        $v = is_string($v) ? trim($v) : '';

        return $v === '' ? null : $v;
    }
}
