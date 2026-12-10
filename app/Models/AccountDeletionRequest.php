<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A customer's request to delete their account, made in the app. Processed by staff (retention rules apply to orders). */
class AccountDeletionRequest extends Model
{
    protected $fillable = ['user_id', 'email', 'reason', 'source', 'status', 'processed_at'];

    protected function casts(): array
    {
        return ['processed_at' => 'datetime'];
    }
}
