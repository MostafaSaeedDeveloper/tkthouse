<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One physical unit for one fixed period. Times, names and price are SNAPSHOTS taken at booking: later edits to the listing
 * never change a sold stay. Not an admission ticket: it has no ticket number and never reaches the scanner.
 */
class StayReservation extends Model
{
    public const HELD = 'held';
    public const CONFIRMED = 'confirmed';
    public const CHECKED_IN = 'checked_in';
    public const CHECKED_OUT = 'checked_out';
    public const CANCELLED = 'cancelled';
    public const NO_SHOW = 'no_show';
    public const EXPIRED = 'expired';
    public const RELEASED = 'released';
    /** Payment verified but no unit could be (re)acquired: paid, needs staff review, voucher suppressed. */
    public const CONFLICT = 'conflict';

    /** Statuses that occupy a unit (a HELD row only while its hold has not expired). */
    public const BLOCKING = [self::HELD, self::CONFIRMED, self::CHECKED_IN];

    /** Statuses that are a paid/committed stay. */
    public const COMMITTED = [self::CONFIRMED, self::CHECKED_IN, self::CHECKED_OUT];

    public const SOURCE_CHECKOUT = 'checkout';
    public const SOURCE_LEGACY = 'legacy_import';
    public const SOURCE_ADMIN = 'admin';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'hold_expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'voucher_sent_at' => 'datetime',
            'terms_snapshot' => 'array',
            'price' => 'decimal:2',
        ];
    }

    public static function newReference(): string
    {
        // Separately namespaced: "ST-" + 8 chars of an alphabet without 0/O/1/I. Admission ticket numbers are digits only.
        do {
            $ref = 'ST-'.substr(str_replace(['0', 'O', '1', 'I', 'L'], '', strtoupper(Str::random(24))), 0, 8);
        } while (strlen($ref) < 11 || static::query()->where('booking_reference', $ref)->exists());

        return $ref;
    }

    public static function newVoucherToken(): string
    {
        return 'stay_'.Str::random(40);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function unitType()
    {
        return $this->belongsTo(StayUnitType::class, 'stay_unit_type_id');
    }

    public function unit()
    {
        return $this->belongsTo(StayUnit::class, 'stay_unit_id');
    }

    public function period()
    {
        return $this->belongsTo(StayPeriod::class, 'stay_period_id');
    }

    public function activity()
    {
        return $this->hasMany(StayActivity::class)->orderBy('id');
    }

    public function isBlocking(): bool
    {
        if ($this->status === self::HELD) {
            return $this->hold_expires_at === null || $this->hold_expires_at->isFuture();
        }

        return in_array($this->status, [self::CONFIRMED, self::CHECKED_IN], true);
    }

    public function snap(string $key, mixed $default = null): mixed
    {
        return data_get($this->terms_snapshot, $key, $default);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::HELD => 'Held (awaiting payment)',
            self::CONFIRMED => 'Confirmed',
            self::CHECKED_IN => 'Checked in',
            self::CHECKED_OUT => 'Checked out',
            self::CANCELLED => 'Cancelled',
            self::NO_SHOW => 'No-show',
            self::EXPIRED => 'Hold expired',
            self::RELEASED => 'Released',
            self::CONFLICT => 'Paid — needs review',
            default => ucfirst((string) $this->status),
        };
    }
}
