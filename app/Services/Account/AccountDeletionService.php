<?php

namespace App\Services\Account;

use App\Enums\AccountDeletionStatus;
use App\Mail\AccountDeletionMail;
use App\Models\AccountDeletionRequest;
use App\Models\MobileDevice;
use App\Models\User;
use App\Services\Mobile\MobileTokenIssuer;
use App\Services\Notifications\AdminNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * The customer side of account deletion: records a VERIFIED request (the public page after an e-mail code, or the app
 * with a valid sign-in), from the website or the app through this one code path.
 *
 * On every verified request the account is signed out everywhere (app tokens, push devices, web sessions,
 * remember-me). The customer may sign in again while the request is open (e.g. to show tickets for an upcoming event);
 * push stays off while a request is open. Nothing is erased here: staff review and process the request
 * (AccountDeletionWorkflow). At most one open request per account; repeating the request never duplicates it or
 * the e-mails.
 */
class AccountDeletionService
{
    public function __construct(private readonly AdminNotifier $notifier)
    {
    }

    /** @return array{0: AccountDeletionRequest, 1: bool} the open request, and whether it was created now */
    public function request(User $user, string $source, ?string $reason = null, ?string $platform = null, ?string $locale = null, ?string $ip = null): array
    {
        $verification = $source === AccountDeletionRequest::SOURCE_WEB ? 'email_code' : 'app_session';
        $platform = $source === AccountDeletionRequest::SOURCE_WEB ? 'web' : (in_array($platform, ['android', 'ios'], true) ? $platform : null);
        $locale = in_array($locale, ['en', 'ar'], true) ? $locale : 'en';

        [$deletion, $created] = DB::transaction(function () use ($user, $source, $reason, $platform, $verification, $locale, $ip) {
            // Serialise concurrent requests for the same account (double taps, web + app at once).
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();

            $open = AccountDeletionRequest::query()->where('user_id', $user->id)->open()->latest('id')->first();
            if ($open) {
                $this->event($open, 'resubmitted', null, null, ['source' => $source, 'platform' => $platform], $ip);

                return [$open, false];
            }

            $deletion = AccountDeletionRequest::query()->create([
                'user_id' => $user->id,
                'email' => $user->email,
                'email_hash' => AccountDeletionRequest::hashEmail((string) $user->email),
                'reason' => filled($reason) ? Str::limit(trim((string) $reason), 500, '') : null,
                'source' => $source,
                'platform' => $platform,
                'verification' => $verification,
                'locale' => $locale,
                'status' => AccountDeletionStatus::Pending,
            ]);
            $this->event($deletion, 'submitted', null, AccountDeletionStatus::Pending->value, ['source' => $source, 'platform' => $platform, 'verification' => $verification], $ip);

            return [$deletion, true];
        });

        $this->signOutEverywhere($user);

        if ($created) {
            Mail::to($user->email)->queue(new AccountDeletionMail('received', $deletion->id, locale: $locale));
            $this->event($deletion, 'customer_emailed', null, null, ['kind' => 'received']);
            $this->notifier->accountDeletionRequested($deletion);
        }
        Log::notice('Account deletion requested.', ['user_id' => $user->id, 'request_id' => $deletion->id, 'source' => $source, 'new' => $created]);

        return [$deletion, $created];
    }

    /** True while the account has a request that staff have not finished. */
    public static function hasOpenRequest(?User $user): bool
    {
        return $user !== null && AccountDeletionRequest::query()->where('user_id', $user->id)->open()->exists();
    }

    /** App tokens, push devices, web sessions and remember-me cookies stop working. Plain queries: no model events. */
    public function signOutEverywhere(User $user): void
    {
        MobileDevice::query()->where('user_id', $user->id)->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
        $user->tokens()->where('name', 'like', MobileTokenIssuer::NAME_PREFIX.'%')->delete();
        DB::table('users')->where('id', $user->id)->update(['remember_token' => Str::random(60)]);
        if (config('session.driver') === 'database' && DB::getSchemaBuilder()->hasTable((string) config('session.table', 'sessions'))) {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }

    public function event(AccountDeletionRequest $request, string $action, ?string $from = null, ?string $to = null, ?array $meta = null, ?string $ip = null, ?User $actor = null, ?string $note = null): void
    {
        $request->events()->create([
            'actor_id' => $actor?->id,
            'actor_type' => $actor ? 'staff' : ($action === 'reminder_sent' || $action === 'customer_emailed' ? 'system' : 'customer'),
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
            'meta' => $meta,
            'ip' => $ip,
        ]);
    }
}
