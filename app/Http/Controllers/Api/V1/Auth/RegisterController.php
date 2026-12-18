<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\RegisterVerifyRequest;
use App\Services\Mobile\MobileRegistrationService;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;

/** Account registration with e-mail verification, same fields and rules as the website registration. */
class RegisterController extends Controller
{
    use AuthResponses;

    public function request(RegisterRequest $request, MobileRegistrationService $registration): JsonResponse
    {
        $result = $registration->start($request->validated(), $request->ip());

        if ($result['status'] === 'limited') {
            return $this->error('too_many_requests', 'Too many codes requested. Please wait a while and try again.', 429);
        }

        return response()->json([
            'message' => 'A 6-digit code has been sent to your email. Enter it to complete registration.',
            'data' => ['challenge_id' => $result['challenge_id'], 'expires_in' => (int) config('mobile.register_otp_ttl_minutes', 10) * 60],
        ], 202)->header('Cache-Control', 'no-store');
    }

    public function verify(RegisterVerifyRequest $request, MobileRegistrationService $registration, MobileTokenIssuer $tokens): JsonResponse
    {
        $result = $registration->complete((string) $request->validated('challenge_id'), trim((string) $request->validated('code')));

        return match ($result['status']) {
            'created' => $this->tokenResponse($tokens->issue($result['user'], $request->validated('device_name'), viaEmailCode: true), 201),
            'taken' => $this->error('email_taken', 'This email is already registered. Please sign in.', 409),
            'invalid' => $this->error('invalid_code', 'Invalid code.', 422, ['errors' => ['code' => ['Invalid code.']]]),
            default => $this->error('registration_expired', 'Registration expired. Please register again.', 410),
        };
    }
}
