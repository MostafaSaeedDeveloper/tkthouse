<?php

namespace App\Http\Resources\Api\V1;

use App\Support\SafeHtml;
use Illuminate\Http\Request;

/** Full public event page: summary + description, house rules, lineup, gallery, ticket types and fees. */
class EventResource extends EventSummaryResource
{
    public function toArray(Request $request): array
    {
        $descriptionHtml = SafeHtml::clean($this->description); // same sanitiser as the website event page
        $rules = collect(preg_split('/\r\n|\r|\n/', (string) $this->house_rules))->map(fn ($r) => trim($r))->filter()->values()->all();

        return parent::toArray($request) + [
            'description_html' => $descriptionHtml !== '' ? $descriptionHtml : null,
            'description_text' => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($descriptionHtml)))) ?: null,
            'house_rules' => $rules,
            'map_url' => $this->map_url ?: null,
            'venue_map_url' => $this->venue_map_url,
            'requires_booking_approval' => (bool) $this->requires_booking_approval,
            'gallery' => $this->whenLoaded('images', fn () => $this->images->map(fn ($image) => ['id' => $image->id, 'url' => $image->path_url])->filter(fn ($i) => $i['url'])->values()),
            'lineup' => LineupResource::collection($this->whenLoaded('lineups')),
            'ticket_types' => TicketTypeResource::collection($this->whenLoaded('tickets')),
            'fees' => $this->whenLoaded('fees', fn () => $this->fees->map(fn ($fee) => [
                'name' => (string) $fee->name,
                'type' => $fee->fee_type === 'percentage' ? 'percentage' : 'fixed',
                'value' => $fee->fee_type === 'percentage' ? (float) $fee->value : Money::of($fee->value),
                'description' => $fee->description,
            ])->values()),
            'share_url' => route('front.events.show', $this->slug),
        ];
    }
}
