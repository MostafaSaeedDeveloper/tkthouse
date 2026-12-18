<?php

namespace App\Http\Resources\Api\V1;

use App\Models\IssuedTicket;
use App\Services\Mobile\MobileTicketPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer's digital ticket. The QR payload is included ONLY when the resource is built with withQr() — used by the
 * single-ticket endpoint after the ownership check — and only while the QR is visible under the website's rules.
 * Lists never contain QR payloads or ticket numbers (the ticket number is what the QR encodes).
 *
 * @mixin IssuedTicket
 */
class TicketResource extends JsonResource
{
    private bool $withQr = false;

    public function withQr(): static
    {
        $this->withQr = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $presenter = app(MobileTicketPresenter::class);
        $user = $request->user();
        $event = $presenter->event($this->resource);
        $status = $presenter->status($this->resource, $event);
        $qr = $presenter->qrState($this->resource, $event);
        $roles = $user ? $presenter->relationship($this->resource, $user) : [];
        $isBuyer = in_array('buyer', $roles, true);

        $name = (string) $this->ticket_name;
        $type = str_contains($name, ' - ') ? trim((string) substr(strstr($name, ' - '), 3)) : $name;

        if ($this->withQr) {
            $qr['payload'] = $presenter->qrPayload($this->resource, $event);
            $qr['format'] = 'qr_code';
        }

        return [
            'id' => (string) $this->uuid,
            'ticket_type' => $type,
            'holder_name' => $this->holder_name,
            'holder_email' => $this->when($this->withQr && ($isBuyer || in_array('holder', $roles, true)), $this->holder_email),
            'status' => $status,
            'checked_in_at' => $status === MobileTicketPresenter::STATUS_USED ? $this->dashboardTicket?->checked_in_at?->toIso8601String() : null,
            'relationship' => $roles,
            'order_number' => $isBuyer ? $this->order?->order_number : null,
            'price' => $isBuyer ? Money::of($this->ticket_price) : null,
            'event' => $event ? EventRefResource::make($event)->resolve($request) : null,
            'qr' => $qr,
            'issued_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
