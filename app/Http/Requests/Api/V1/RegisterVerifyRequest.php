<?php

namespace App\Http\Requests\Api\V1;

class RegisterVerifyRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'string', 'size:48', 'alpha_num'],
            'code' => ['required', 'string', 'max:10'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
