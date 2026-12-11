<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One mobile "place order" request (Idempotency-Key) and the order it created. Mobile API only. */
class MobileCheckoutRequest extends Model
{
    protected $fillable = ['user_id', 'idempotency_key', 'request_hash', 'order_id'];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
