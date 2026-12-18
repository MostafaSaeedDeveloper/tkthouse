<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Audit trail of an account-deletion request: every customer, staff and system action, never edited or deleted. */
class AccountDeletionRequestEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['account_deletion_request_id', 'actor_id', 'actor_type', 'action', 'from_status', 'to_status', 'note', 'meta', 'ip'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function label(): string
    {
        return match ($this->action) {
            'submitted' => 'Request submitted',
            'resubmitted' => 'Customer confirmed again (request already open)',
            'review_started' => 'Review started',
            'taken_over' => 'Review taken over',
            'note' => 'Internal note',
            'on_hold' => 'Put on hold',
            'hold_cleared' => 'Hold cleared',
            'completed' => 'Account deleted',
            'completion_failed' => 'Deletion failed (rolled back)',
            'rejected' => 'Request closed without deletion',
            'customer_emailed' => 'Customer emailed',
            'reminder_sent' => 'Overdue reminder sent to staff',
            'customer_email_failed' => 'Customer e-mail could not be queued',
            default => ucfirst(str_replace('_', ' ', $this->action)),
        };
    }
}
