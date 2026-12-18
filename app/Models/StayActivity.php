<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail of stay creation, mapping, assignment and status changes. */
class StayActivity extends Model
{
    protected $table = 'stay_activity';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['properties' => 'array'];
    }

    public static function record(string $action, array $attributes = []): self
    {
        return static::query()->create($attributes + [
            'action' => $action,
            'actor_user_id' => $attributes['actor_user_id'] ?? auth()->id(),
            'created_at' => now(),
        ]);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
