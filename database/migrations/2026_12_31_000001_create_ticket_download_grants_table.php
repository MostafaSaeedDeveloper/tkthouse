<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * S2 (additive): random, expiring, revocable ticket download grants. Only a SHA-256 of the token is stored, so a
 * database read does not give anyone a working link. Nothing existing is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ticket_download_grants')) {
            return; // idempotent: safe to re-run
        }

        Schema::create('ticket_download_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('purpose', 32); // whatsapp, whatsapp_fetch, checkout, recovery
            $table->timestamp('expires_at');
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['ticket_id', 'revoked_at']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_download_grants');
    }
};
