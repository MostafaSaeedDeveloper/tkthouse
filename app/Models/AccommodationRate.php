<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The price of ONE accommodation unit for a whole stay. Never derived from nightly prices. */
class AccommodationRate extends Model
{
    protected $table = 'event_ticket_accommodation_rates';

    protected $fillable = ['event_ticket_id', 'accommodation_period_id', 'price', 'is_enabled'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
        ];
    }

    public function ticket()
    {
        return $this->belongsTo(EventTicket::class, 'event_ticket_id');
    }

    public function period()
    {
        return $this->belongsTo(AccommodationPeriod::class, 'accommodation_period_id');
    }

    public function isSellable(): bool
    {
        return $this->is_enabled && $this->price !== null && (float) $this->price >= 0;
    }
}
