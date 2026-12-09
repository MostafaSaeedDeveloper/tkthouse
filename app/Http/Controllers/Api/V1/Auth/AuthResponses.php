<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Resources\Api\V1\UserResource;
use Illuminate\Http\JsonResponse;

/** Shared JSON shapes for the auth endpoints. */
trait AuthResponses
{
    /** @param array{token: string, token_type: string, expires_at: ?string, user: \App\Models\User} $issued */
    protected function tokenResponse(array $issued, int $status = 200): JsonResponse
    {
        return response()->json(['data' => [
            'token' => $issued['token'],
            'token_type' => $issued['token_type'],
            'expires_at' => $issued['expires_at'],
            'user' => UserResource::make($issued['user'])->resolve(),
        ]], $status)->header('Cache-Control', 'no-store');
    }

    protected function error(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code] + $extra, $status)->header('Cache-Control', 'no-store');
    }
}
