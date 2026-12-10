<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Services\Account\AccountDeletionCodeService;
use App\Services\Account\AccountDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Public "Delete your TKT House account" page (Google Play's account-deletion web resource). Works without the app
 * and without signing in: the customer proves they own the e-mail with a 6-digit code, then the request is recorded
 * exactly like the in-app one (AccountDeletionService). It never reveals whether an e-mail has an account.
 */
class AccountDeletionPageController extends Controller
{
    private const SESSION = 'account_deletion';

    public function show(Request $request): View
    {
        $pending = $request->session()->get(self::SESSION);

        return view('front.account-deletion.show', [
            'step' => session('account_deletion_done') ? 'done' : (is_array($pending) ? 'code' : 'email'),
            'email' => is_array($pending) ? $pending['email'] : ($request->user()?->email ?? ''),
        ]);
    }

    public function send(Request $request, AccountDeletionCodeService $codes): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $codes->send($data['email'], $request->session()->getId(), $request->ip());
        if ($result === 'limited') {
            return back()->withInput()->withErrors(['email' => 'Too many requests. Please try again in an hour.']);
        }

        $request->session()->put(self::SESSION, ['email' => mb_strtolower(trim($data['email'])), 'reason' => $data['reason'] ?? null]);

        return redirect()->route('account.deletion.show')->with('status', $result === 'cooldown'
            ? 'A code was sent a moment ago. Check your inbox (and spam), or wait 30 seconds and start again.'
            : 'If this email belongs to a TKT House account, a 6-digit code is on its way. It expires in 10 minutes.');
    }

    public function confirm(Request $request, AccountDeletionCodeService $codes, AccountDeletionService $deletions): RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION);
        if (! is_array($pending)) {
            return redirect()->route('account.deletion.show');
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm you want your account deleted.']);

        $user = $codes->verify($pending['email'], trim($data['code']), $request->session()->getId());
        if (! $user) {
            return back()->withErrors(['code' => 'That code is not valid or has expired.']);
        }

        $deletions->request($user, 'web', $pending['reason'] ?? null, null, $this->locale($request), $request->ip());
        $request->session()->forget(self::SESSION);

        return redirect()->route('account.deletion.show')->with('account_deletion_done', true);
    }

    private function locale(Request $request): string
    {
        return $request->query('lang') === 'ar' || $request->input('lang') === 'ar' || app()->getLocale() === 'ar' ? 'ar' : 'en';
    }

    public function restart(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESSION);

        return redirect()->route('account.deletion.show');
    }
}
