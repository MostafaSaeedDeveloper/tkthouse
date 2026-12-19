<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A named fixed stay window. starts_at/ends_at are stored in the application timezone (the app convention) and represent the
 * organiser's LOCAL arrival / departure in $timezone. Intervals are half-open: [starts_at, ends_at).
 */
class StayPeriod extends Model
{
    protected $fillable = ['event_id', 'key', 'name', 'starts_at', 'ends_at', 'start_date', 'end_date', 'timezone', 'sales_status', 'is_confirmed', 'sales_starts_at', 'sales_ends_at', 'sort_order'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'start_date' => 'date',
            'end_date' => 'date',
            'sales_starts_at' => 'datetime',
            'sales_ends_at' => 'datetime',
            'is_confirmed' => 'boolean',
        ];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function rates()
    {
        return $this->hasMany(StayRate::class);
    }

    public function hasTimes(): bool
    {
        return $this->starts_at !== null && $this->ends_at !== null;
    }

    public function localStart(): ?CarbonImmutable
    {
        return $this->starts_at ? CarbonImmutable::parse($this->starts_at)->setTimezone($this->timezone ?: config('app.timezone')) : null;
    }

    public function localEnd(): ?CarbonImmutable
    {
        return $this->ends_at ? CarbonImmutable::parse($this->ends_at)->setTimezone($this->timezone ?: config('app.timezone')) : null;
    }

    public function nights(): ?int
    {
        $s = $this->localStart() ?? ($this->start_date ? CarbonImmutable::parse($this->start_date) : null);
        $e = $this->localEnd() ?? ($this->end_date ? CarbonImmutable::parse($this->end_date) : null);

        return $s && $e ? max(0, (int) $s->startOfDay()->diffInDays($e->startOfDay())) : null;
    }

    /** "31 Dec 2026 – 2 Jan 2027": years always shown so a year-boundary stay is never ambiguous. */
    public function dateRangeLabel(): string
    {
        $s = $this->localStart() ?? ($this->start_date ? CarbonImmutable::parse($this->start_date) : null);
        $e = $this->localEnd() ?? ($this->end_date ? CarbonImmutable::parse($this->end_date) : null);
        if (! $s || ! $e) {
            return 'Dates to be confirmed';
        }

        return $s->format('j M Y').' – '.$e->format('j M Y');
    }

    public function shortRangeLabel(): string
    {
        $s = $this->localStart() ?? ($this->start_date ? CarbonImmutable::parse($this->start_date) : null);
        $e = $this->localEnd() ?? ($this->end_date ? CarbonImmutable::parse($this->end_date) : null);
        if (! $s || ! $e) {
            return 'Dates to be confirmed';
        }

        return $s->year === $e->year ? $s->format('j M').' – '.$e->format('j M Y') : $s->format('j M Y').' – '.$e->format('j M Y');
    }

    public function isOpenForSale(?\DateTimeInterface $at = null): bool
    {
        $at = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now();

        return $this->sales_status === 'open' && $this->is_confirmed && $this->hasTimes()
            && (! $this->sales_starts_at || $at->gte($this->sales_starts_at))
            && (! $this->sales_ends_at || $at->lt($this->sales_ends_at))
            && $at->lt($this->ends_at);
    }
}
