<?php

namespace App\Http\Requests\Api\V1;

class OtpVerifyRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'max:10'],
            'challenge_id' => ['required', 'string', 'size:48', 'alpha_num'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
