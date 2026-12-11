<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A push token of one installed app (FCM registration token). Mobile API only. */
class MobileDevice extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'token', 'platform', 'app_version', 'locale', 'personal_access_token_id', 'last_seen_at', 'invalidated_at'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'last_seen_at' => 'datetime', 'invalidated_at' => 'datetime'];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('invalidated_at');
    }
}
