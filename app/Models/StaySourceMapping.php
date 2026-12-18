<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StaySourceMapping extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'confirmed_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function sourceTicket()
    {
        return $this->belongsTo(EventTicket::class, 'source_event_ticket_id');
    }

    public function unitType()
    {
        return $this->belongsTo(StayUnitType::class, 'stay_unit_type_id');
    }

    public function period()
    {
        return $this->belongsTo(StayPeriod::class, 'stay_period_id');
    }

    /** Ticket type ids withdrawn from NEW sales by an activated accommodation listing (checked on every checkout). */
    public static function retiredTicketIds(): array
    {
        return static::query()->whereNotNull('retired_at')->pluck('source_event_ticket_id')->map(fn ($v) => (int) $v)->all();
    }
}
