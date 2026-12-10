<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Sign-out and device/token management. Only the customer's own app tokens are visible or revocable. */
class TokenController extends Controller
{
    use AuthResponses;

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        // This install stops receiving the account's push notifications as soon as it signs out.
        \App\Models\MobileDevice::query()->where('personal_access_token_id', $token->id)->delete();
        $token->delete();

        return response()->json(['message' => 'Signed out.'])->header('Cache-Control', 'no-store');
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $count = $this->appTokens($request)->delete();
        \App\Models\MobileDevice::query()->where('user_id', $request->user()->id)->delete();

        return response()->json(['message' => 'Signed out on all devices.', 'data' => ['revoked' => $count]])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $currentId = $request->user()->currentAccessToken()->id;

        $tokens = $this->appTokens($request)->orderByDesc('last_used_at')->orderByDesc('id')->get()->map(fn ($token) => [
            'id' => $token->id,
            'device_name' => Str::after((string) $token->name, MobileTokenIssuer::NAME_PREFIX),
            'current' => (int) $token->id === (int) $currentId,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
            'expires_at' => $token->expires_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $tokens])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, int $tokenId): JsonResponse
    {
        $deleted = $this->appTokens($request)->whereKey($tokenId)->delete();
        if ($deleted) {
            \App\Models\MobileDevice::query()->where('user_id', $request->user()->id)->where('personal_access_token_id', $tokenId)->delete();
        }

        if (! $deleted) {
            return $this->error('not_found', 'Not found.', 404);
        }

        return response()->json(['message' => 'Device signed out.'])->header('Cache-Control', 'no-store');
    }

    private function appTokens(Request $request)
    {
        return $request->user()->tokens()->where('name', 'like', MobileTokenIssuer::NAME_PREFIX.'%');
    }
}
