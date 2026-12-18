<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Dedupe/outcome record for one push notification to one account (unique per user + key). */
class MobilePushDelivery extends Model
{
    protected $fillable = ['user_id', 'key', 'type', 'status', 'sent_count', 'failed_count', 'sent_device_ids', 'last_error'];

    protected function casts(): array
    {
        return ['sent_device_ids' => 'array'];
    }
}
