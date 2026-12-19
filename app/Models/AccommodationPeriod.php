<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** A fixed stay an accommodation event offers (e.g. "Night 1"). Customers pick one of these; they never type dates. */
class AccommodationPeriod extends Model
{
    protected $table = 'event_accommodation_periods';

    protected $fillable = ['event_id', 'name', 'check_in_at', 'check_out_at', 'is_active', 'needs_confirmation', 'sort_order'];

    protected function casts(): array
    {
        return [
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'is_active' => 'boolean',
            'needs_confirmation' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function rates()
    {
        return $this->hasMany(AccommodationRate::class, 'accommodation_period_id');
    }

    /** Both times set and check-out after check-in. */
    public function hasValidDates(): bool
    {
        return $this->check_in_at && $this->check_out_at && $this->check_out_at->gt($this->check_in_at);
    }

    /** Can customers book this stay? Active, both moments set, check-out after check-in, and times confirmed. */
    public function isSellable(): bool
    {
        return $this->is_active && ! $this->needs_confirmation && $this->hasValidDates();
    }

    /** Nights between the check-in and check-out calendar days (a 14:00 → 12:00 next day stay is one night). */
    public function nights(): int
    {
        return self::nightsBetween($this->check_in_at, $this->check_out_at);
    }

    public static function nightsBetween(?Carbon $in, ?Carbon $out): int
    {
        if (! $in || ! $out || $out->lte($in)) {
            return 0;
        }

        return max(1, (int) $in->copy()->startOfDay()->diffInDays($out->copy()->startOfDay()));
    }

    /** "31 Dec – 1 Jan" */
    public function shortRange(): string
    {
        if (! $this->hasValidDates()) {
            return 'Dates not set';
        }

        return $this->check_in_at->format('j M').' – '.$this->check_out_at->format('j M');
    }

    /** Sold order items for this stay (any status), used to protect history when a stay is edited or removed. */
    public function soldCount(): int
    {
        return OrderItem::query()->where('accommodation_period_id', $this->id)->count();
    }
}
