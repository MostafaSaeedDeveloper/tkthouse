<?php

namespace App\Http\Requests\Api\V1;

class OrderIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:all,paid,pending,failed,canceled,refunded'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('mobile.max_per_page', 50)],
        ];
    }
}
