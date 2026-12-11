<?php

namespace App\Http\Requests\Api\V1;

class LoginRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'login' => ['required', 'string', 'max:255'], // e-mail or username, as on the website
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
