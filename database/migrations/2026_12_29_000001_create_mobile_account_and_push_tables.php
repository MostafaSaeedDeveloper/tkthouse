<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive (new tables only) for the customer app:
 *  - mobile_devices: push tokens (FCM registration tokens), several per account; a token belongs to one account at a time.
 *  - mobile_notification_preferences: per-account consent; transactional and marketing are separate.
 *  - mobile_push_deliveries: one row per (account, notification key) so a retried job, a repeated status change or a
 *    duplicate gateway callback can never push the same message twice.
 *  - account_deletion_requests: in-app "delete my account" requests (handled by staff; see docs/mobile/12).
 * Nothing existing reads or writes these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->string('platform', 16);
            $table->string('app_version', 32)->nullable();
            $table->string('locale', 8)->nullable();
            $table->unsignedBigInteger('personal_access_token_id')->nullable()->index();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'invalidated_at']);
        });

        Schema::create('mobile_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('transactional')->default(true);
            $table->boolean('event_reminders')->default(true);
            $table->boolean('marketing')->default(false);
            $table->timestamp('marketing_consented_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mobile_push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 120);
            $table->string('type', 40);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('sent_count')->default(0);
            $table->unsignedSmallInteger('failed_count')->default(0);
            $table->json('sent_device_ids')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'key']);
        });

        Schema::create('account_deletion_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email');
            $table->string('reason', 500)->nullable();
            $table->string('source', 16)->default('app');
            $table->string('status', 16)->default('pending');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletion_requests');
        Schema::dropIfExists('mobile_push_deliveries');
        Schema::dropIfExists('mobile_notification_preferences');
        Schema::dropIfExists('mobile_devices');
    }
};
