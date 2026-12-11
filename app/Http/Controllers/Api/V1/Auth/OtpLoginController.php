<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\OtpRequestRequest;
use App\Http\Requests\Api\V1\OtpVerifyRequest;
use App\Services\Auth\EmailOtpService;
use App\Services\Auth\GuestOrderAccess;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Passwordless e-mail code sign-in, reusing the website's EmailOtpService unchanged. On the website a code is bound to
 * the browser session; here it is bound to a random challenge id that only this app instance received, so the code
 * cannot be redeemed from another device. Codes are never returned by the API.
 */
class OtpLoginController extends Controller
{
    use AuthResponses;

    private const CHALLENGE_PREFIX = 'api:';

    public function request(OtpRequestRequest $request, EmailOtpService $otp): JsonResponse
    {
        $challengeId = Str::random(48);
        $status = $otp->send((string) $request->validated('email'), self::CHALLENGE_PREFIX.$challengeId, $request->ip());

        if ($status === 'limited') {
            return $this->error('too_many_requests', 'Too many codes requested. Please wait a while and try again.', 429);
        }

        if ($status === 'cooldown') {
            return $this->error('otp_cooldown', 'A code was just sent. Please wait a few seconds before asking for another.', 429)
                ->header('Retry-After', '30');
        }

        // Identical answer whether or not the address has an account (no account enumeration).
        return response()->json([
            'message' => 'If this email can receive a code, it is on its way.',
            'data' => ['challenge_id' => $challengeId, 'expires_in' => 600, 'resend_after' => 30],
        ])->header('Cache-Control', 'no-store');
    }

    public function verify(OtpVerifyRequest $request, EmailOtpService $otp, MobileTokenIssuer $tokens): JsonResponse
    {
        $user = $otp->verify(
            (string) $request->validated('email'),
            trim((string) $request->validated('code')),
            self::CHALLENGE_PREFIX.$request->validated('challenge_id'),
        );

        if (! $user) {
            return $this->error('invalid_code', 'That code is not valid or has expired. Check the latest email, or ask for a new code.', 422,
                ['errors' => ['code' => ['That code is not valid or has expired.']]]);
        }

        if ($user->is_active === false) {
            return $this->error('account_disabled', 'This account is disabled. Please contact support.', 403);
        }

        if (! $tokens->canIssueFor($user)) {
            return $this->error('account_not_permitted', 'Staff accounts sign in with their password on the website.', 403);
        }

        // Same effects as a successful website code sign-in (AuthOtpController::verify): the mailbox is now proven.
        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        GuestOrderAccess::releaseFor($user);
        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();

        return $this->tokenResponse($tokens->issue($user, $request->validated('device_name'), viaEmailCode: true));
    }
}
