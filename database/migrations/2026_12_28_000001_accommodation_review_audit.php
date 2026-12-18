<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: the historical-sales review records WHAT a reviewer decided for each order line, precisely enough to apply it safely
 * later: the unit type (needed for lines without a product link), the verified remaining quantity with its reason (partial
 * refunds), and a fingerprint of the order/item state at decision time so a later change makes the decision stale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stay_legacy_decisions', function (Blueprint $table) {
            $table->foreignId('stay_unit_type_id')->nullable()->after('stay_period_id')->constrained('stay_unit_types')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->nullable()->after('stay_unit_type_id'); // reviewer-verified remaining entitlement
            $table->string('reason', 500)->nullable()->after('quantity');
            $table->string('basis', 64)->nullable()->after('reason');                         // state fingerprint at decision time
            $table->unsignedInteger('version')->default(1)->after('basis');
        });
    }

    public function down(): void
    {
        Schema::table('stay_legacy_decisions', function (Blueprint $table) {
            $table->dropForeign(['stay_unit_type_id']);
            $table->dropColumn(['stay_unit_type_id', 'quantity', 'reason', 'basis', 'version']);
        });
    }
};
