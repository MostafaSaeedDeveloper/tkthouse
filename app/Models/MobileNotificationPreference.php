<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Push consent per account. Transactional (orders, payments, tickets) and marketing are separate; marketing is opt-in. */
class MobileNotificationPreference extends Model
{
    protected $fillable = ['user_id', 'transactional', 'event_reminders', 'marketing', 'marketing_consented_at'];

    protected function casts(): array
    {
        return ['transactional' => 'boolean', 'event_reminders' => 'boolean', 'marketing' => 'boolean', 'marketing_consented_at' => 'datetime'];
    }

    public static function for(User $user): self
    {
        return self::query()->firstOrNew(['user_id' => $user->id], ['transactional' => true, 'event_reminders' => true, 'marketing' => false]);
    }
}
