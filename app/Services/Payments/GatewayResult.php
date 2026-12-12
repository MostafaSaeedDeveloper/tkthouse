<?php

namespace App\Services\Payments;

/** Outcome of asking a gateway (server to server) about one payment. */
final class GatewayResult
{
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const PENDING = 'pending';
    /** Could not be determined (network error, unexpected response). Never treated as paid or failed. */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $status,
        public readonly ?string $transactionId = null,
        public readonly ?float $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $reference = null,
        public readonly ?string $message = null,
        public readonly array $raw = [],
        /** Provider's own numeric transaction id when it differs from the id the attempt is keyed by (Fawaterk v3: transactions.id vs intent_key). */
        public readonly ?string $providerOrderId = null,
    ) {
    }

    public static function unknown(string $message): self
    {
        return new self(self::UNKNOWN, message: $message);
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }
}
