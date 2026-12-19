<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'event_id',
        'event_ticket_id',
        'ticket_id',
        'ticket_name',
        'ticket_price',
        'quantity',
        'line_total',
        'holder_name',
        'holder_email',
        'holder_phone',
        'holder_gender',
        'holder_social_profile',
        'ticket_category',
        'accommodation_period_id',
        'accommodation_check_in_at',
        'accommodation_check_out_at',
        'accommodation_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'accommodation_check_in_at' => 'datetime',
            'accommodation_check_out_at' => 'datetime',
            'accommodation_snapshot' => 'array',
        ];
    }

    /**
     * Accommodation item? Stamped on every sale made since accommodation exists. Older items take a DERIVED label from the verified
     * ticket type they are linked to (event_ticket_id), never from their text; with no link they stay admission/unknown.
     */
    public function isAccommodation(): bool
    {
        if ($this->ticket_category !== null) {
            return $this->ticket_category === EventTicket::ACCOMMODATION;
        }

        return $this->event_ticket_id && $this->eventTicket?->isAccommodation();
    }

    /** The stay bought, exactly as it was sold (snapshot). Null for admission items and for older accommodation sales without a stay. */
    public function stay(): ?array
    {
        $s = $this->accommodation_snapshot;

        return is_array($s) && ! empty($s['check_in_at']) ? $s : null;
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function eventTicket()
    {
        return $this->belongsTo(EventTicket::class, 'event_ticket_id');
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function issuedTickets()
    {
        return $this->hasMany(IssuedTicket::class);
    }
}
