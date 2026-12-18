<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Compact event reference used inside orders and tickets. @mixin \App\Models\Event */
class EventRefResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => (string) $this->slug,
            'name' => (string) $this->name,
            'status' => $this->hasEnded() ? 'ended' : ($this->isArchived() ? 'archived' : 'upcoming'),
            'starts_on' => $this->event_date?->toDateString(),
            'start_time' => $this->event_time ? substr((string) $this->event_time, 0, 5) : null,
            'ends_on' => $this->end_date?->toDateString(),
            'date_label' => $this->event_date ? $this->formatted_date_range : null,
            'location' => (string) $this->location,
            'cover_image_url' => $this->cover_image_url,
        ];
    }
}
