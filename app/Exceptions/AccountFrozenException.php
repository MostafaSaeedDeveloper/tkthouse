<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Thrown by AccountFreeze when a customer with an open deletion request tries to change the account (profile,
 * sign-in details, devices, preferences) or to place a new order. JSON callers (mobile API, website AJAX) get
 * 409 {code: deletion_pending}; normal website forms go back with the message as an error.
 */
class AccountFrozenException extends RuntimeException
{
    public function __construct(public readonly string $action)
    {
        $key = 'account_deletion.frozen.'.$action;
        parent::__construct(\Illuminate\Support\Facades\Lang::has($key) ? __($key) : __('account_deletion.frozen.generic'));
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->is('api') || $request->is('api/*')) {
            return response()->json(['ok' => false, 'message' => $this->getMessage(), 'code' => 'deletion_pending'], 409)
                ->header('Cache-Control', 'no-store');
        }

        return back()->withInput($request->except(['password', 'password_confirmation', 'current_password']))
            ->withErrors(['account' => $this->getMessage()])
            ->with('error', $this->getMessage());
    }
}
