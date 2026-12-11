<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Event;
use App\Services\Checkout\CheckoutSelection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Event card data. Only public fields: nothing about orders, revenue, staff or internal settings.
 *
 * @mixin Event
 */
class EventSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tickets = $this->relationLoaded('tickets') ? $this->tickets : null;
        $active = $tickets?->where('status', 'active');
        $priceFrom = $active && $active->isNotEmpty() ? $active->min(fn ($t) => $t->currentPrice()) : null;
        $ended = $this->hasEnded();

        return [
            'id' => $this->id,
            'slug' => (string) $this->slug,
            'name' => (string) $this->name,
            'status' => $ended ? 'ended' : 'upcoming',
            'is_bookable' => ! $ended && app(CheckoutSelection::class)->isEventBookable($this->resource) && ($active === null || $active->isNotEmpty()),
            'is_sold_out' => ! $ended && $tickets !== null && $this->allTicketsSoldOut(),
            'starts_on' => $this->event_date?->toDateString(),
            'start_time' => $this->event_time ? substr((string) $this->event_time, 0, 5) : null,
            'ends_on' => $this->end_date?->toDateString(),
            'date_label' => $this->event_date ? $this->formatted_date_range : null,
            'timezone' => 'Africa/Cairo',
            'location' => (string) $this->location,
            'cover_image_url' => $this->cover_image_url,
            'banner_image_url' => $this->event_banner_url,
            'price_from' => Money::of($priceFrom),
        ];
    }
}
