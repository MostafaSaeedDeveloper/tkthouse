<?php

namespace App\Models;

use App\Enums\AccountDeletionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's request to delete their account (from the app or the public page /account/delete).
 * Workflow and data handling: App\Services\Account\AccountDeletionWorkflow / AccountDeletionProcessor,
 * docs/mobile/14-account-deletion.md.
 */
class AccountDeletionRequest extends Model
{
    public const SOURCE_WEB = 'web';
    public const SOURCE_APP = 'app';

    /** Documented reasons a request may be closed without deleting the account. Each needs a written explanation. */
    public const REJECTION_REASONS = [
        'customer_withdrew' => 'The customer asked to cancel the request',
        'duplicate' => 'Duplicate of another request for the same account',
        'not_a_customer_account' => 'Not a customer account (staff accounts are closed by an administrator)',
        'legal_hold' => 'Legal obligation, active dispute or chargeback, or an authority\'s request to preserve the data',
        'fraud_investigation' => 'Open fraud or security investigation involving the account',
    ];

    protected $fillable = [
        'user_id', 'email', 'email_hash', 'reason', 'source', 'platform', 'verification', 'locale', 'status',
        'reviewer_id', 'review_started_at', 'decided_by', 'decision_code', 'decision_note', 'hold_reason', 'follow_up_at',
        'processed_at', 'result', 'customer_notified_at', 'last_reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AccountDeletionStatus::class,
            'processed_at' => 'datetime',
            'review_started_at' => 'datetime',
            'follow_up_at' => 'datetime',
            'customer_notified_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'result' => 'array',
        ];
    }

    public static function hashEmail(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AccountDeletionRequestEvent::class)->orderBy('id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', AccountDeletionStatus::openValues());
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /** Website / Android / iOS, for staff. */
    public function sourceLabel(): string
    {
        return match (true) {
            $this->source === self::SOURCE_WEB => 'Website',
            $this->platform === 'android' => 'Android app',
            $this->platform === 'ios' => 'iOS app',
            default => 'Mobile app',
        };
    }

    /** "m•••@example.com": enough for staff to recognise the address without showing it in full in lists. */
    public function maskedEmail(): string
    {
        $email = (string) $this->email;
        if (! str_contains($email, '@')) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }

    /** DEL-000123: the reference shown to staff and in customer e-mails. */
    public function reference(): string
    {
        return 'DEL-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** Open longer than the handling period (config account_deletion.handling_days). */
    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->created_at !== null
            && $this->created_at->lte(now()->subDays((int) config('account_deletion.handling_days', 30)));
    }

    public function isOnHold(): bool
    {
        return $this->isOpen() && filled($this->hold_reason);
    }
}
