<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Price of ONE unit for the WHOLE period. A null amount means unavailable — never free. */
class StayRate extends Model
{
    protected $fillable = ['event_id', 'stay_unit_type_id', 'stay_period_id', 'amount', 'currency', 'is_enabled', 'is_suggested'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'is_suggested' => 'boolean', 'amount' => 'decimal:2'];
    }

    public function isSellable(): bool
    {
        return $this->is_enabled && ! $this->is_suggested && $this->amount !== null && (float) $this->amount >= 0;
    }

    public function unitType()
    {
        return $this->belongsTo(StayUnitType::class, 'stay_unit_type_id');
    }

    public function period()
    {
        return $this->belongsTo(StayPeriod::class, 'stay_period_id');
    }
}
