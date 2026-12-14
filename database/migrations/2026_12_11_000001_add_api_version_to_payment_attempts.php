<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fawaterk API v2 -> v3 migration. Additive and nullable: every existing attempt keeps NULL, which the application reads as "v2"
 * (the only version that existed when it was created). New v3 attempts store 'v3' and are never re-labelled (the model forbids it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payment_attempts', 'api_version')) {
            return;
        }

        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->string('api_version', 10)->nullable()->after('provider');
            $table->index(['provider', 'api_version', 'status'], 'payment_attempts_provider_version_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payment_attempts', function (Blueprint $table) {
            $table->dropIndex('payment_attempts_provider_version_status_idx');
            $table->dropColumn('api_version');
        });
    }
};
