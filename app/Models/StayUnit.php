<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StayUnit extends Model
{
    protected $fillable = ['event_id', 'stay_unit_type_id', 'code', 'label', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function type()
    {
        return $this->belongsTo(StayUnitType::class, 'stay_unit_type_id');
    }

    public function reservations()
    {
        return $this->hasMany(StayReservation::class);
    }
}
