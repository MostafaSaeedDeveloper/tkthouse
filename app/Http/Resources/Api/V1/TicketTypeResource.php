<?php

namespace App\Http\Resources\Api\V1;

use App\Models\EventTicket;
use App\Services\Checkout\CheckoutSelection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ticket type as the public event page shows it. Prices come from EventTicket::currentPrice() (timed discounts included)
 * and the per-order limit from CheckoutSelection — the same values checkout enforces. Availability is status-based:
 * the platform has no per-type stock counter, so no remaining quantity is published.
 *
 * @mixin EventTicket
 */
class TicketTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $bookableEvent = $this->relationLoaded('event') && $this->event ? app(CheckoutSelection::class)->isEventBookable($this->event) : null;
        $active = $this->status === 'active';
        $discounted = $this->hasActiveDiscount();

        return [
            'id' => $this->id,
            'name' => (string) $this->name,
            'label' => $this->label,
            'description' => $this->description,
            'color' => $this->color,
            'status' => $active ? 'available' : 'sold_out',
            'is_available' => $active && $bookableEvent !== false,
            'price' => Money::of($this->price),
            'current_price' => Money::of($this->currentPrice()),
            'discount' => $discounted ? [
                'type' => $this->discount_type,
                'label' => $this->discount_type === 'percent' ? $this->discountPercentLabel() : null,
                'ends_at' => $this->discount_ends_at?->toIso8601String(),
            ] : null,
            'is_couple' => (bool) $this->is_couple,
            'gender' => $this->gender,
            'quantity' => [
                'min' => $this->is_couple ? 2 : 1,
                'max' => app(CheckoutSelection::class)->maxAllowedQuantity($this->resource),
                'step' => $this->is_couple ? 2 : 1,
            ],
        ];
    }
}
