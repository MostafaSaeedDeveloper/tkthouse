<?php

namespace App\Http\Requests\Api\V1;

class TicketIndexRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['when' => ['nullable', 'in:upcoming,past,all']];
    }
}
