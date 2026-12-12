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
        /** The vendor API key: the v3 webhook signatures are HMAC-SHA256 keyed with it (the OAuth credentials are not used for that). */
        public readonly ?string $apiKey = null,
        public readonly ?string $vendorKey = null,
    ) {
    }

    public static function forAccount(?IntegrationAccount $account): self
    {
        if ($account) {
            return new self(
                trim((string) $account->field('client_id')),
                trim((string) $account->secret('client_secret')),
                self::normalizeBase((string) $account->field('api_url')),
                self::nullIfBlank($account->secret('api_key')),
                self::nullIfBlank($account->secret('vendor_key')),
            );
        }

        return new self(
            trim((string) config('services.fawaterak.client_id')),
            trim((string) config('services.fawaterak.client_secret')),
            self::normalizeBase((string) config('services.fawaterak.v3_url')),
            self::nullIfBlank(config('services.fawaterak.api_key')),
        );
    }

    public function isComplete(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '' && $this->baseUrl !== '';
    }

    /** Keys that may sign a v3 webhook (vendor key first, then the API key). */
    public function webhookKeys(): array
    {
        return array_values(array_unique(array_filter([$this->vendorKey, $this->apiKey])));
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
