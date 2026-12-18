<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One download link for one ticket (S2). The plain token exists only in the link; see TicketAccess. */
class TicketDownloadGrant extends Model
{
    protected $fillable = ['ticket_id', 'token_hash', 'purpose', 'expires_at', 'max_uses', 'uses', 'last_used_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
