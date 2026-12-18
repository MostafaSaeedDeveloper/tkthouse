<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    public const TYPE_TICKET = 'ticket';
    public const TYPE_STAY = 'stay';

    protected $fillable = [
        'order_id',
        'item_type',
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
    ];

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

    /** Lines that issue admission tickets: everything that is not explicitly a stay (old rows default to ticket). */
    public function isAdmission(): bool
    {
        return ($this->item_type ?? self::TYPE_TICKET) !== self::TYPE_STAY;
    }

    public function isStay(): bool
    {
        return $this->item_type === self::TYPE_STAY;
    }

    public function scopeAdmission($query)
    {
        return $query->where(fn ($q) => $q->where($q->getModel()->getTable().'.item_type', '!=', self::TYPE_STAY)->orWhereNull($q->getModel()->getTable().'.item_type'));
    }

    public function stayReservations()
    {
        return $this->hasMany(StayReservation::class);
    }

    public function issuedTickets()
    {
        return $this->hasMany(IssuedTicket::class);
    }
}
