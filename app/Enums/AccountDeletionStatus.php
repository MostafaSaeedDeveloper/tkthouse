<?php

namespace App\Enums;

/** The one list of account-deletion request statuses (database values, labels, badge colours). */
enum AccountDeletionStatus: string
{
    case Pending = 'pending';
    case InReview = 'in_review';
    case Completed = 'completed';
    case Rejected = 'rejected';

    /** Requests that still need staff action. A customer has at most one of these at a time. */
    public const OPEN = [self::Pending, self::InReview];

    public function isOpen(): bool
    {
        return in_array($this, self::OPEN, true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::InReview => 'In review',
            self::Completed => 'Completed',
            self::Rejected => 'Rejected',
        };
    }

    /** a-badge variant in the admin UI. */
    public function badge(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::InReview => 'info',
            self::Completed => 'success',
            self::Rejected => 'danger',
        };
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_map(fn (self $s) => $s->value, self::OPEN);
    }
}
