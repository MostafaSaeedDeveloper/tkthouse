<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accommodation as an extension of the existing event / ticket model (additive only).
 *
 *  - events.event_type: standard (every existing event) | accommodation.
 *  - events.accommodation_selector_enabled: the explicit switch that moves accommodation tickets from the regular ticket list to the
 *    stay selector. Off by default, so nothing changes for a live event until an administrator turns it on.
 *  - event_tickets.ticket_category: admission (every existing ticket) | accommodation, plus guest capacity and the shared unit count.
 *  - event_accommodation_periods / event_ticket_accommodation_rates: the fixed stays an event offers and each ticket's price per stay.
 *  - order_items: an immutable record of what was bought (category, stay, check-in/out, snapshot). No foreign keys from order_items
 *    to the new tables: removing configuration can never cascade into sales history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('events', 'event_type')) {
            Schema::table('events', function (Blueprint $table) {
                $table->string('event_type', 20)->default('standard')->after('status');
                $table->boolean('accommodation_selector_enabled')->default(false)->after('event_type');
            });
        }

        if (! Schema::hasColumn('event_tickets', 'ticket_category')) {
            Schema::table('event_tickets', function (Blueprint $table) {
                $table->string('ticket_category', 20)->default('admission')->after('event_id');
                $table->unsignedSmallInteger('minimum_guests')->nullable()->after('ticket_category');
                $table->unsignedSmallInteger('maximum_guests')->nullable()->after('minimum_guests');
                $table->unsignedInteger('accommodation_inventory')->nullable()->after('maximum_guests');
                // How sales made before stays existed (no stay recorded) count against inventory: null = not decided yet,
                // all_periods = they occupy every stay, excluded = already deducted from the quantity entered by the administrator.
                $table->string('legacy_commitments', 20)->nullable()->after('accommodation_inventory');
            });
        }

        if (! Schema::hasTable('event_accommodation_periods')) {
            Schema::create('event_accommodation_periods', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_id')->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->dateTime('check_in_at')->nullable();
                $table->dateTime('check_out_at')->nullable();
                $table->boolean('is_active')->default(true);
                // Dates known, times not yet confirmed by an administrator (e.g. prepared by the After Hours seeder): never sellable.
                $table->boolean('needs_confirmation')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['event_id', 'sort_order']);
            });
        }

        if (! Schema::hasTable('event_ticket_accommodation_rates')) {
            Schema::create('event_ticket_accommodation_rates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_ticket_id')->constrained('event_tickets')->cascadeOnDelete();
                $table->foreignId('accommodation_period_id')->constrained('event_accommodation_periods')->cascadeOnDelete();
                $table->decimal('price', 10, 2)->nullable();
                $table->boolean('is_enabled')->default(false);
                $table->timestamps();
                $table->unique(['event_ticket_id', 'accommodation_period_id'], 'acc_rate_ticket_period_unique');
            });
        }

        if (! Schema::hasColumn('order_items', 'ticket_category')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->string('ticket_category', 20)->nullable()->after('event_ticket_id');
                $table->unsignedBigInteger('accommodation_period_id')->nullable()->after('ticket_category');
                $table->dateTime('accommodation_check_in_at')->nullable()->after('accommodation_period_id');
                $table->dateTime('accommodation_check_out_at')->nullable()->after('accommodation_check_in_at');
                $table->json('accommodation_snapshot')->nullable()->after('accommodation_check_out_at');
                $table->index(['event_ticket_id', 'ticket_category'], 'order_items_ticket_category_idx');
            });
        }
    }

    public function down(): void
    {
        // Additive and safe to keep; rolling back drops only the new columns/tables (no existing data lives in them).
        if (Schema::hasColumn('order_items', 'ticket_category')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropIndex('order_items_ticket_category_idx');
                $table->dropColumn(['ticket_category', 'accommodation_period_id', 'accommodation_check_in_at', 'accommodation_check_out_at', 'accommodation_snapshot']);
            });
        }
        Schema::dropIfExists('event_ticket_accommodation_rates');
        Schema::dropIfExists('event_accommodation_periods');
        if (Schema::hasColumn('event_tickets', 'ticket_category')) {
            Schema::table('event_tickets', function (Blueprint $table) {
                $table->dropColumn(['ticket_category', 'minimum_guests', 'maximum_guests', 'accommodation_inventory', 'legacy_commitments']);
            });
        }
        if (Schema::hasColumn('events', 'event_type')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropColumn(['event_type', 'accommodation_selector_enabled']);
            });
        }
    }
};
