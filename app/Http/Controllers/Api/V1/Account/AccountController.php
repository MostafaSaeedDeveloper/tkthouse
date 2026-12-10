<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Api\V1\Auth\AuthResponses;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\AccountDeletionRequest;
use App\Services\Account\AccountDeletionService;
use App\Services\Auth\EmailChangeService;
use App\Services\Checkout\CheckoutIdentity;
use App\Services\Mobile\MobileTokenIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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
        if (AccountDeletionService::hasOpenRequest($user)) {
            return $this->deletionPending();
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
        if (AccountDeletionService::hasOpenRequest($request->user())) {
            return $this->deletionPending();
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        if (! $emailChange->confirm($request->user(), trim($data['code']))) {
            return $this->error('invalid_code', 'That code is not valid or has expired.', 422, ['errors' => ['code' => ['That code is not valid or has expired.']]]);
        }

        return response()->json(['message' => 'Your email was updated and verified.', 'data' => UserResource::make($request->user()->fresh())->resolve($request)])
            ->header('Cache-Control', 'no-store');
    }

    /** While a deletion request is open the sign-in details are frozen, so the account can't be quietly recovered or re-pointed. */
    private function deletionPending(): JsonResponse
    {
        return $this->error('deletion_pending', 'Your account has an open deletion request, so its email and password cannot be changed. Contact support to cancel the request.', 409);
    }

    /** Sets a first password on a passwordless account, only right after an e-mail-code sign-in (website rule). */
    public function setPassword(Request $request): JsonResponse
    {
        $user = $request->user();
        if (AccountDeletionService::hasOpenRequest($user)) {
            return $this->deletionPending();
        }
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
     * Account deletion REQUEST (store requirement; the public web page /account/delete records the same). Staff review
     * and process it (erasing or anonymising personal data, keeping financial records); the customer is e-mailed when
     * it is received and again only once it has actually been completed. The app is signed out everywhere at once and
     * push stops. Repeating the request returns the open one; it is never duplicated.
     */
    public function requestDeletion(Request $request, AccountDeletionService $deletions): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'confirm' => ['accepted'],
            'platform' => ['nullable', 'string', 'in:android,ios'],
            'locale' => ['nullable', 'string', 'in:en,ar'],
        ]);
        [$deletion, $created] = $deletions->request($request->user(), 'app', $data['reason'] ?? null, $data['platform'] ?? null, $data['locale'] ?? null, $request->ip());

        return response()->json([
            'message' => $created
                ? 'Your deletion request was received. It is not deleted yet: our team reviews it, and we will email you once your account has been deleted. You have been signed out.'
                : 'You already have an open deletion request. We will email you once your account has been deleted. You have been signed out.',
            'data' => $this->deletionPayload($deletion),
        ], $created ? 202 : 200)->header('Cache-Control', 'no-store');
    }

    /** GET /me/deletion-request — the latest request's status, without staff notes or personal data. */
    public function deletionStatus(Request $request): JsonResponse
    {
        $deletion = AccountDeletionRequest::query()->where('user_id', $request->user()->id)->latest('id')->first();

        return response()->json(['data' => $deletion ? $this->deletionPayload($deletion) : null])->header('Cache-Control', 'no-store');
    }

    private function deletionPayload(AccountDeletionRequest $deletion): array
    {
        return [
            'id' => $deletion->id,
            'reference' => $deletion->reference(),
            'status' => $deletion->status->value,
            'open' => $deletion->isOpen(),
            'on_hold' => $deletion->isOnHold(),
            'requested_at' => $deletion->created_at?->toIso8601String(),
            'processed_at' => $deletion->processed_at?->toIso8601String(),
        ];
    }
}
