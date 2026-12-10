<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Api\V1\Auth\AuthResponses;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Services\Auth\EmailChangeService;
use App\Services\Checkout\CheckoutIdentity;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;

/**
 * The customer's own account, with the SAME rules as the website account area (CustomerDashboardController,
 * AccountPasswordController). Session-based checks are replaced by their token equivalent: a "fresh e-mail code
 * sign-in" is a token issued by an e-mail code within the last 30 minutes (MobileTokenIssuer::recentEmailCode).
 */
class AccountController extends Controller
{
    use AuthResponses;

    /** PATCH /me — name and phone, as on the website. The e-mail is changed with a code (requestEmailChange). */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
        ]);
        $user = $request->user();
        $user->update(['name' => trim($data['name']), 'phone' => filled($data['phone'] ?? null) ? trim($data['phone']) : null]);

        return response()->json(['message' => 'Your details were saved.', 'data' => UserResource::make($user->fresh())->resolve($request)])
            ->header('Cache-Control', 'no-store');
    }

    public function requestEmailChange(Request $request, EmailChangeService $emailChange, CheckoutIdentity $identity): JsonResponse
    {
        $user = $request->user();
        if ($identity->isStaff($user)) {
            return $this->error('forbidden', 'Not allowed.', 403);
        }
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'current_password' => ['nullable', 'string'],
        ]);

        if ($user->passwordless_since === null) {
            if (! filled($data['current_password'] ?? null) || ! Hash::check($data['current_password'], (string) $user->password)) {
                return $this->error('password_required', 'Enter your current password to change your email.', 422,
                    ['errors' => ['current_password' => ['Enter your current password to change your email.']]]);
            }
        } elseif (! MobileTokenIssuer::recentEmailCode($user)) {
            return $this->error('reauth_required', 'For your security, sign out and sign in again with an email code, then change your email.', 403);
        }

        if ($emailChange->request($user, $data['email']) === 'limited') {
            return $this->error('rate_limited', 'Too many requests. Please try again later.', 429);
        }

        return response()->json(['message' => 'If this address can be used, a 6-digit code is on its way. Your email changes only after you enter it.'])
            ->header('Cache-Control', 'no-store');
    }

    public function confirmEmailChange(Request $request, EmailChangeService $emailChange): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        if (! $emailChange->confirm($request->user(), trim($data['code']))) {
            return $this->error('invalid_code', 'That code is not valid or has expired.', 422, ['errors' => ['code' => ['That code is not valid or has expired.']]]);
        }

        return response()->json(['message' => 'Your email was updated and verified.', 'data' => UserResource::make($request->user()->fresh())->resolve($request)])
            ->header('Cache-Control', 'no-store');
    }

    /** Sets a first password on a passwordless account, only right after an e-mail-code sign-in (website rule). */
    public function setPassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->passwordless_since === null) {
            return $this->error('password_exists', 'This account already has a password. Use "Forgot password" to change it.', 409);
        }
        if (! MobileTokenIssuer::recentEmailCode($user)) {
            return $this->error('reauth_required', 'For your security, sign in again with an email code, then set your password.', 403);
        }
        $data = $request->validate(['password' => ['required', 'confirmed', Password::min(8)]]);
        $user->forceFill(['password' => $data['password'], 'passwordless_since' => null])->save();

        return response()->json(['message' => 'Your password is set. You can still sign in with an email code any time.'])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Account deletion REQUEST (store requirement). The website has no self-service deletion and orders/tickets are
     * financial records, so the request is recorded for the team to process under the retention policy; the app is
     * signed out everywhere at once and push stops. Nothing is erased automatically.
     */
    public function requestDeletion(Request $request): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500'], 'confirm' => ['accepted']]);
        $user = $request->user();

        $deletion = AccountDeletionRequest::query()->firstOrCreate(
            ['user_id' => $user->id, 'status' => 'pending'],
            ['email' => $user->email, 'reason' => $data['reason'] ?? null, 'source' => 'app'],
        );
        MobileDevice::query()->where('user_id', $user->id)->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        $user->tokens()->where('name', 'like', MobileTokenIssuer::NAME_PREFIX.'%')->delete();
        Log::notice('Account deletion requested from the app.', ['user_id' => $user->id, 'request_id' => $deletion->id]);

        return response()->json([
            'message' => 'Your deletion request was received. We will confirm by email once it is processed. You have been signed out.',
            'data' => ['id' => $deletion->id, 'status' => $deletion->status, 'requested_at' => $deletion->created_at?->toIso8601String()],
        ], 202)->header('Cache-Control', 'no-store');
    }
}
