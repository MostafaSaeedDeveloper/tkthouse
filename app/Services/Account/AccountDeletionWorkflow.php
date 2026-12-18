<?php

namespace App\Services\Account;

use App\Enums\AccountDeletionStatus;
use App\Mail\AccountDeletionMail;
use App\Models\AccountDeletionRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The staff side of account deletion: Pending → In review → Completed (or Rejected, for a documented reason only).
 *
 * Every transition locks the request row, re-checks its status inside the transaction (so two admins can never
 * process it at once, and repeating an action is harmless), and writes an audit event plus an activity-log entry.
 * Only the admin who started the review may decide; another admin must explicitly take it over first.
 * Completion is refused while the account still has tickets for an upcoming event, open orders or refunds in flight:
 * the request is put on hold instead, with the reason, and the customer is told.
 */
class AccountDeletionWorkflow
{
    public function __construct(
        private readonly AccountDeletionAnalyzer $analyzer,
        private readonly AccountDeletionProcessor $processor,
        private readonly AccountDeletionService $service,
    ) {
    }

    public function startReview(AccountDeletionRequest $request, User $admin, ?string $ip = null): AccountDeletionRequest
    {
        return $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $ip) {
            if ($locked->status === AccountDeletionStatus::InReview && $locked->reviewer_id === $admin->id) {
                return $locked; // already yours: idempotent
            }
            $this->expect($locked, [AccountDeletionStatus::Pending], 'Only a pending request can be taken into review. Refresh the page.');
            $locked->forceFill(['status' => AccountDeletionStatus::InReview, 'reviewer_id' => $admin->id, 'review_started_at' => now()])->save();
            $this->audit($locked, $admin, 'review_started', AccountDeletionStatus::Pending->value, AccountDeletionStatus::InReview->value, null, null, $ip);

            return $locked;
        });
    }

    public function takeOver(AccountDeletionRequest $request, User $admin, string $note, ?string $ip = null): AccountDeletionRequest
    {
        $note = $this->requireText($note, 'note', 'Say why you are taking this request over.');

        return $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $note, $ip) {
            $this->expect($locked, [AccountDeletionStatus::InReview], 'Only a request in review can be taken over.');
            if ($locked->reviewer_id === $admin->id) {
                return $locked;
            }
            $previous = $locked->reviewer_id;
            $locked->forceFill(['reviewer_id' => $admin->id])->save();
            $this->audit($locked, $admin, 'taken_over', null, null, $note, ['previous_reviewer_id' => $previous], $ip);

            return $locked;
        });
    }

    public function addNote(AccountDeletionRequest $request, User $admin, string $note, ?string $ip = null): void
    {
        $note = $this->requireText($note, 'note', 'Write a note.');
        $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $note, $ip) {
            $this->audit($locked, $admin, 'note', null, null, $note, null, $ip);
        });
    }

    /**
     * The request cannot be completed yet (e.g. tickets for an upcoming event). It stays In review, with the reason
     * and a follow-up date; the customer is told why, in plain words written by staff.
     */
    public function putOnHold(AccountDeletionRequest $request, User $admin, string $reason, ?Carbon $followUp, ?string $ip = null): AccountDeletionRequest
    {
        $reason = $this->requireText($reason, 'hold_reason', 'Explain why the deletion cannot be completed yet.');
        if ($followUp && $followUp->isPast()) {
            throw ValidationException::withMessages(['follow_up_at' => 'The follow-up date must be in the future.']);
        }

        [$locked, $email, $locale] = $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $reason, $followUp, $ip) {
            $this->expectReviewer($locked, $admin);
            $locked->forceFill(['hold_reason' => $reason, 'follow_up_at' => $followUp])->save();
            $this->audit($locked, $admin, 'on_hold', null, null, $reason, ['follow_up_at' => $followUp?->toDateString()], $ip);

            return [$locked, $this->recipient($locked), $locked->locale ?: 'en'];
        });

        $this->notify($locked, $email, new AccountDeletionMail('on_hold', $locked->id, $reason, $followUp?->toDateString(), $locale));

        return $locked;
    }

    public function clearHold(AccountDeletionRequest $request, User $admin, ?string $ip = null): AccountDeletionRequest
    {
        return $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $ip) {
            $this->expectReviewer($locked, $admin);
            if (! $locked->isOnHold()) {
                return $locked;
            }
            $locked->forceFill(['hold_reason' => null, 'follow_up_at' => null])->save();
            $this->audit($locked, $admin, 'hold_cleared', null, null, null, null, $ip);

            return $locked;
        });
    }

    /** Closed without deletion, for a documented reason only, with an explanation the customer receives. */
    public function reject(AccountDeletionRequest $request, User $admin, string $code, string $explanation, ?string $ip = null): AccountDeletionRequest
    {
        if (! array_key_exists($code, AccountDeletionRequest::REJECTION_REASONS)) {
            throw ValidationException::withMessages(['decision_code' => 'Choose one of the documented reasons.']);
        }
        $explanation = $this->requireText($explanation, 'decision_note', 'Write the explanation the customer will receive.', 20);

        [$locked, $email, $locale] = $this->locked($request, function (AccountDeletionRequest $locked) use ($admin, $code, $explanation, $ip) {
            $this->expectReviewer($locked, $admin);
            $locked->forceFill([
                'status' => AccountDeletionStatus::Rejected,
                'decided_by' => $admin->id,
                'decision_code' => $code,
                'decision_note' => $explanation,
                'processed_at' => now(),
            ])->save();
            $this->audit($locked, $admin, 'rejected', AccountDeletionStatus::InReview->value, AccountDeletionStatus::Rejected->value, $explanation, ['reason' => $code], $ip);

            return [$locked, $this->recipient($locked), $locked->locale ?: 'en'];
        });

        $this->notify($locked, $email, new AccountDeletionMail('rejected', $locked->id, $explanation, null, $locale));

        return $locked;
    }

    /**
     * Erases / anonymises the customer's personal data (AccountDeletionProcessor) and closes the request, in ONE
     * transaction: if anything fails nothing is changed and the request stays In review. The completion e-mail is
     * queued only after the transaction has committed. Repeating it on a completed request does nothing.
     *
     * @param  string  $confirmation  must be the request reference (DEL-000123), typed by the admin
     */
    public function complete(AccountDeletionRequest $request, User $admin, string $confirmation, ?string $ip = null): AccountDeletionRequest
    {
        if (strtoupper(trim($confirmation)) !== $request->reference()) {
            throw ValidationException::withMessages(['confirmation' => 'Type '.$request->reference().' to confirm the deletion.']);
        }

        try {
            [$locked, $email, $locale, $fresh] = DB::transaction(function () use ($request, $admin, $ip) {
                $locked = AccountDeletionRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();
                if ($locked->status === AccountDeletionStatus::Completed) {
                    return [$locked, null, null, false]; // already done (double submit, another tab): nothing to repeat
                }
                $this->expectReviewer($locked, $admin);

                $scope = $this->analyzer->scope($locked);
                if ($scope['user']) {
                    DB::table('users')->where('id', $scope['user']->id)->lockForUpdate()->first();
                }
                $blockers = $this->analyzer->blockers($scope);
                if ($blockers !== []) {
                    throw ValidationException::withMessages(['confirmation' => 'This account cannot be deleted yet: '.implode(' ', array_column($blockers, 'label')).' Put the request on hold instead.']);
                }

                $email = $this->recipient($locked);
                $locale = $locked->locale ?: 'en';

                $result = $this->processor->process($locked, $scope);

                $locked->forceFill([
                    'status' => AccountDeletionStatus::Completed,
                    'decided_by' => $admin->id,
                    'processed_at' => now(),
                    'hold_reason' => null,
                    'follow_up_at' => null,
                    'result' => array_diff_key($result, ['profile_image' => true]),
                ])->save();
                $this->audit($locked, $admin, 'completed', AccountDeletionStatus::InReview->value, AccountDeletionStatus::Completed->value, null, array_diff_key($result, ['profile_image' => true]), $ip);

                return [$locked->setAttribute('result', $result), $email, $locale, true];
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Rolled back: nothing was changed. Recorded outside the failed transaction so the attempt is not lost.
            Log::error('Account deletion processing failed.', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            $this->audit($request, $admin, 'completion_failed', null, null, null, ['error' => class_basename($e)], $ip);
            throw ValidationException::withMessages(['confirmation' => 'The deletion could not be completed and nothing was changed. The error was logged; try again or escalate.']);
        }

        if (! $fresh) {
            return $locked;
        }

        $image = (string) (($locked->result ?? [])['profile_image'] ?? '');
        $locked->setAttribute('result', array_diff_key($locked->result ?? [], ['profile_image' => true]));
        if ($image !== '' && ! str_contains($image, '..')) {
            rescue(fn () => Storage::disk('public')->delete($image), report: false);
        }

        if ($email) {
            $this->notify($locked, $email, new AccountDeletionMail('completed', $locked->id, null, null, $locale));
        }

        return $locked;
    }

    // ── helpers ────────────────────────────────────────────────────────────────────────────────────────────────

    /** Runs $work on a fresh, row-locked copy of the request inside a transaction. */
    private function locked(AccountDeletionRequest $request, callable $work): mixed
    {
        return DB::transaction(function () use ($request, $work) {
            $locked = AccountDeletionRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            return $work($locked);
        });
    }

    /** @param list<AccountDeletionStatus> $allowed */
    private function expect(AccountDeletionRequest $request, array $allowed, string $message): void
    {
        if (! in_array($request->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function expectReviewer(AccountDeletionRequest $request, User $admin): void
    {
        $this->expect($request, [AccountDeletionStatus::InReview], 'Start the review first. Closed requests cannot be changed.');
        if ($request->reviewer_id !== $admin->id) {
            throw ValidationException::withMessages(['status' => 'Another admin is reviewing this request. Take it over first if you need to act on it.']);
        }
    }

    private function requireText(?string $text, string $field, string $message, int $min = 3): string
    {
        $text = trim((string) $text);
        if (mb_strlen($text) < $min) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return mb_substr($text, 0, 2000);
    }

    /** Where the customer is told: the account's current address, or the one given on the request. */
    private function recipient(AccountDeletionRequest $request): ?string
    {
        $email = $request->user_id ? DB::table('users')->where('id', $request->user_id)->value('email') : null;
        $email = $email && ! str_ends_with((string) $email, '@'.AccountDeletionProcessor::DELETED_DOMAIN) ? $email : $request->email;

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? (string) $email : null;
    }

    private function notify(AccountDeletionRequest $request, ?string $email, AccountDeletionMail $mail): void
    {
        if (! $email) {
            return;
        }
        try {
            Mail::to($email)->queue($mail);
        } catch (Throwable $e) {
            // The decision stands; the failure is visible in the history so staff can follow up by hand.
            Log::error('Account deletion e-mail could not be queued.', ['request_id' => $request->id, 'kind' => $mail->kind, 'error' => $e->getMessage()]);
            $this->service->event($request, 'customer_email_failed', null, null, ['kind' => $mail->kind]);

            return;
        }
        $request->forceFill(['customer_notified_at' => now()])->save();
        $this->service->event($request, 'customer_emailed', null, null, ['kind' => $mail->kind]);
    }

    private function audit(AccountDeletionRequest $request, User $admin, string $action, ?string $from, ?string $to, ?string $note, ?array $meta, ?string $ip): void
    {
        $this->service->event($request, $action, $from, $to, $meta, $ip, $admin, $note);
        activity('account_deletion')
            ->performedOn($request)
            ->causedBy($admin)
            ->withProperties(['action' => $action, 'from' => $from, 'to' => $to] + ($meta ? ['meta' => array_intersect_key($meta, array_flip(['reason', 'previous_reviewer_id', 'follow_up_at']))] : []))
            ->log('Account deletion request '.$request->reference().': '.$action);
    }
}
