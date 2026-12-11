<?php

namespace App\Http\Requests\Api\V1;

class EventIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'when' => ['nullable', 'in:upcoming,previous'],
            'q' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:120'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('mobile.max_per_page', 50)],
        ];
    }
}
