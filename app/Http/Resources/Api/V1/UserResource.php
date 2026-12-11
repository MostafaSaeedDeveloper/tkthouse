<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in customer's own profile. Never includes password data, roles/permissions, affiliate, routing,
 * login-IP or any back-office fields.
 *
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => (string) $this->name,
            'email' => (string) $this->email,
            'phone' => $this->phone,
            'email_verified' => $this->email_verified_at !== null,
            'has_password' => $this->passwordless_since === null,
            'avatar_url' => $this->profileImageUrl(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
