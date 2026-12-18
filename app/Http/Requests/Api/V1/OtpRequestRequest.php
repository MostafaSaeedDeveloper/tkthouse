<?php

namespace App\Http\Requests\Api\V1;

class OtpRequestRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return ['email' => ['required', 'email', 'max:255']];
    }
}
