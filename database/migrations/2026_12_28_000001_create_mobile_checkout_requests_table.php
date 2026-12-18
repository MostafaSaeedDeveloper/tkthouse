<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive (new table only): remembers which order a mobile "place order" request created, keyed by the customer and the
 * Idempotency-Key the app sent, so a double tap, a network retry or an app restart can never create a second order.
 * Nothing existing reads or writes this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_checkout_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_checkout_requests');
    }
};
