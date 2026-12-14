<?php

namespace App\Services\Payments\Refunds;

class RefundGatewayManager
{
    /** Only providers with a documented refund API appear here. Fawaterak: API v3 only (v2 payments report "unsupported" and stay manual). */
    private const GATEWAYS = ['paymob' => PaymobRefundGateway::class, 'fawaterak' => FawaterakRefundGateway::class, 'fake' => FakeRefundGateway::class];

    public function for(string $provider): ?RefundGateway
    {
        $class = self::GATEWAYS[$provider] ?? null;

        return $class ? app($class) : null;
    }
}
