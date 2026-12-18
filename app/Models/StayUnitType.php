<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StayUnitType extends Model
{
    public const STATUSES = ['draft', 'on_sale', 'closed', 'hidden'];

    protected $fillable = ['event_id', 'key', 'name', 'capacity_min', 'capacity_max', 'inventory_target', 'max_per_order', 'sort_order', 'status', 'short_text', 'booking_terms'];

    protected function casts(): array
    {
        return ['source_snapshot' => 'array', 'source_price' => 'decimal:2'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function units()
    {
        return $this->hasMany(StayUnit::class)->orderBy('sort_order')->orderBy('id');
    }

    public function rates()
    {
        return $this->hasMany(StayRate::class);
    }

    public function capacityLabel(): ?string
    {
        $min = $this->capacity_min;
        $max = $this->capacity_max;
        if (! $min && ! $max) {
            return null;
        }
        if ($min && $max && $min !== $max) {
            return "{$min}–{$max} guests";
        }
        $n = $max ?: $min;

        return $n.' '.($n === 1 ? 'guest' : 'guests');
    }

    public function maxPerOrder(): int
    {
        return max(1, (int) ($this->max_per_order ?: \App\Support\SystemSettings::get('default_max_tickets_per_order', 10)));
    }
}
