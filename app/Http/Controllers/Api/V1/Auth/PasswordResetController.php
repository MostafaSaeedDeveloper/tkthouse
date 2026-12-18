<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ForgotPasswordRequest;
use App\Services\Auth\EmailOtpService;
use App\Services\Checkout\CheckoutIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

/**
 * Password recovery: sends the website's existing reset e-mail (same broker, same notification, same expiry and
 * throttle). The customer finishes the reset on the website and then signs in to the app. Staff accounts are
 * skipped silently, and the answer never reveals whether an account exists.
 */
class PasswordResetController extends Controller
{
    use AuthResponses;

    public function forgot(ForgotPasswordRequest $request, CheckoutIdentity $identity): JsonResponse
    {
        $user = EmailOtpService::findUser((string) $request->validated('email'));

        if ($user && $user->is_active !== false && ! $identity->isStaff($user)) {
            Password::broker()->sendResetLink(['email' => $user->email]);
        }

        return response()->json(['message' => 'If an account exists for this email, a password reset link is on its way.'])
            ->header('Cache-Control', 'no-store');
    }
}
