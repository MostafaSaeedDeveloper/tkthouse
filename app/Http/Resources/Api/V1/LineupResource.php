<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\EventLineup */
class LineupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $instagram = trim((string) $this->instagram);

        return [
            'id' => $this->id,
            'artist_name' => (string) $this->artist_name,
            'image_url' => $this->image_url,
            'instagram' => $instagram !== '' ? $instagram : null,
            'performance_date' => $this->performance_date?->toDateString(),
            'performance_time' => $this->performance_time,
        ];
    }
}
