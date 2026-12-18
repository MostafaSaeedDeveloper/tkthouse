<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Customer e-mails about an account-deletion request, in the standard TKT House layout, English or Arabic:
 *   received  — the request was recorded (sent once, when it is first created)
 *   completed — the account HAS been deleted (only queued after the processing transaction committed)
 *   on_hold   — it cannot be completed yet, with the reason (e.g. tickets for an upcoming event)
 *   rejected  — it was closed without deletion, with the documented reason and how to appeal or resubmit
 * Carries only the request number, dates and a staff-written explanation: no account data, tokens or links with secrets.
 * Queued with retries; the queued payload holds plain values (never the request model, whose e-mail is minimised on completion).
 */
class AccountDeletionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const KINDS = ['received', 'completed', 'on_hold', 'rejected'];

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600];

    public function __construct(
        public string $kind,
        public int $requestId,
        public ?string $explanation = null,
        public ?string $followUp = null,
        string $locale = 'en',
    ) {
        abort_unless(in_array($kind, self::KINDS, true), 500);
        $this->locale(in_array($locale, ['en', 'ar'], true) ? $locale : 'en');
        $this->onQueue((string) config('account_deletion.mail_queue', 'default'));
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('account_deletion.mail.'.$this->kind.'.subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.account-deletion.message', with: [
            'kind' => $this->kind,
            'reference' => 'DEL-'.str_pad((string) $this->requestId, 6, '0', STR_PAD_LEFT),
            'explanation' => $this->explanation,
            'followUp' => $this->followUp,
            'contactEmail' => \App\Support\SystemSettings::get('contact_email'),
            'contactUrl' => url('/contact'),
            'timeframeDays' => config('account_deletion.public_timeframe_days'),
        ]);
    }
}
