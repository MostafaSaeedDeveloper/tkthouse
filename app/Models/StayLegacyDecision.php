<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StayLegacyDecision extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function period()
    {
        return $this->belongsTo(StayPeriod::class, 'stay_period_id');
    }
}
