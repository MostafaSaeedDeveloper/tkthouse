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

        $locale = $this->locale($request);
        app()->setLocale($locale);

        return view('front.account-deletion.show', [
            'step' => session('account_deletion_done') ? 'done' : (is_array($pending) ? 'code' : 'email'),
            'email' => is_array($pending) ? $pending['email'] : ($request->user()?->email ?? ''),
            'reference' => session('account_deletion_reference'),
            'existing' => session('account_deletion_existing'),
            'locale' => $locale,
            'timeframeDays' => config('account_deletion.public_timeframe_days'),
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
            return back()->withInput()->withErrors(['email' => __('account_deletion.page.msg_limited', [], $this->locale($request))]);
        }

        $request->session()->put(self::SESSION, ['email' => mb_strtolower(trim($data['email'])), 'reason' => $data['reason'] ?? null, 'locale' => $this->locale($request)]);

        return redirect($this->page($request))->with('status', __($result === 'cooldown' ? 'account_deletion.page.msg_cooldown' : 'account_deletion.page.msg_sent', [], $this->locale($request)));
    }

    public function confirm(Request $request, AccountDeletionCodeService $codes, AccountDeletionService $deletions): RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION);
        if (! is_array($pending)) {
            return redirect($this->page($request));
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => __('account_deletion.page.msg_tick', [], $this->locale($request))]);

        $user = $codes->verify($pending['email'], trim($data['code']), $request->session()->getId());
        if (! $user) {
            return back()->withErrors(['code' => __('account_deletion.page.msg_invalid', [], $this->locale($request))]);
        }

        [$deletion, $created] = $deletions->request($user, 'web', $pending['reason'] ?? null, null, $this->locale($request), $request->ip());
        $request->session()->forget(self::SESSION);

        // Asking again shows the open request's status (proved by the same e-mail code) instead of pretending it is new.
        $existing = $created ? null : [
            'state' => $deletion->isOnHold() ? 'on_hold' : ($deletion->status->value === 'in_review' ? 'in_review' : 'pending'),
            'date' => $deletion->created_at?->toDateString(),
        ];

        return redirect($this->page($request))->with('account_deletion_done', true)
            ->with('account_deletion_reference', $deletion->reference())
            ->with('account_deletion_existing', $existing);
    }

    /** English unless ?lang=ar / a lang=ar form field / the site is in Arabic. */
    private function locale(Request $request): string
    {
        $pending = $request->session()->get(self::SESSION);
        $asked = $request->input('lang', $request->query('lang'));
        if (in_array($asked, ['en', 'ar'], true)) {
            return $asked;
        }
        if (is_array($pending) && in_array($pending['locale'] ?? null, ['en', 'ar'], true)) {
            return $pending['locale'];
        }

        return app()->getLocale() === 'ar' ? 'ar' : 'en';
    }

    private function page(Request $request): string
    {
        return route('account.deletion.show', $this->locale($request) === 'ar' ? ['lang' => 'ar'] : []);
    }

    public function restart(Request $request): RedirectResponse
    {
        $page = $this->page($request);
        $request->session()->forget(self::SESSION);

        return redirect($page);
    }
}
