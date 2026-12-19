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
        // Only a product owned by the mapping's own source event: a mapping that points at another event's product (left by an
        // earlier version) never withdraws that event's offer.
        return static::query()->whereNotNull('retired_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('event_tickets')->whereColumn('event_tickets.id', 'stay_source_mappings.source_event_ticket_id')
                ->whereColumn('event_tickets.event_id', 'stay_source_mappings.source_event_id'))
            ->pluck('source_event_ticket_id')->map(fn ($v) => (int) $v)->all();
    }
}
