<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

/**
 * Accommodation as a new event type. ADDITIVE ONLY:
 *  - events: event_type (default 'standard' => every existing row, After Hours included, stays standard), source event link,
 *    stable setup key, timezone, booking terms, stay sales pause marker;
 *  - order_items: item_type (default 'ticket' => every existing line keeps the admission path; nothing is reclassified by text);
 *  - eight new stay_* tables. History tables never cascade-delete (restrict), so a reservation or its audit trail cannot vanish
 *    with a parent row.
 * No existing data is updated, no column is dropped or renamed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'event_type')) {
                $table->string('event_type', 20)->default('standard')->after('status');
                $table->unsignedBigInteger('source_event_id')->nullable()->after('event_type');
                $table->string('setup_key', 100)->nullable()->after('source_event_id');
                $table->string('timezone', 64)->nullable()->after('setup_key');
                $table->text('booking_terms')->nullable()->after('timezone');
                $table->timestamp('stay_sales_paused_at')->nullable()->after('booking_terms');
                $table->index('event_type');
                $table->index('source_event_id');
                $table->unique('setup_key');
                $table->foreign('source_event_id')->references('id')->on('events')->restrictOnDelete();
            }
        });

        Schema::table('order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('order_items', 'item_type')) {
                $table->string('item_type', 20)->default('ticket')->after('order_id');
                $table->index('item_type');
            }
        });

        Schema::create('stay_unit_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->string('key', 64);                       // stable internal identifier (never the display name)
            $table->string('name');
            $table->unsignedSmallInteger('capacity_min')->nullable();
            $table->unsignedSmallInteger('capacity_max')->nullable();
            $table->unsignedInteger('inventory_target')->nullable(); // organiser-approved physical count (null = not confirmed)
            $table->unsignedSmallInteger('max_per_order')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('status', 20)->default('draft'); // draft | on_sale | closed | hidden
            $table->string('short_text', 255)->nullable();
            $table->text('booking_terms')->nullable();
            $table->unsignedBigInteger('source_event_ticket_id')->nullable(); // source product link (legacy listing)
            $table->decimal('source_price', 10, 2)->nullable();             // kept apart from period rates
            $table->json('source_snapshot')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'key']);
            $table->index('source_event_ticket_id');
        });

        Schema::create('stay_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('stay_unit_type_id')->constrained('stay_unit_types')->restrictOnDelete();
            $table->string('code', 64);
            $table->string('label')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['event_id', 'code']);
            $table->index(['stay_unit_type_id', 'is_active']);
        });

        Schema::create('stay_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->string('key', 64);
            $table->string('name');
            $table->dateTime('starts_at')->nullable();  // app timezone; null = time not confirmed yet
            $table->dateTime('ends_at')->nullable();
            $table->date('start_date')->nullable();     // local arrival date (kept even while times are unknown)
            $table->date('end_date')->nullable();
            $table->string('timezone', 64)->default('Africa/Cairo');
            $table->string('sales_status', 20)->default('closed'); // open | closed
            $table->boolean('is_confirmed')->default(false);       // organiser verified dates + times
            $table->dateTime('sales_starts_at')->nullable();
            $table->dateTime('sales_ends_at')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['event_id', 'key']);
        });

        Schema::create('stay_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->foreignId('stay_unit_type_id')->constrained('stay_unit_types')->restrictOnDelete();
            $table->foreignId('stay_period_id')->constrained('stay_periods')->restrictOnDelete();
            $table->decimal('amount', 10, 2)->nullable(); // null = unavailable, never free
            $table->string('currency', 3)->default('EGP');
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_suggested')->default(false); // prefilled from a source product; needs organiser confirmation
            $table->timestamps();
            $table->unique(['stay_unit_type_id', 'stay_period_id']);
            $table->index('event_id');
        });

        Schema::create('stay_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('order_item_id')->nullable();
            $table->unsignedSmallInteger('unit_index')->default(1); // n-th unit of the source order item
            $table->foreignId('stay_unit_type_id')->constrained('stay_unit_types')->restrictOnDelete();
            $table->foreignId('stay_unit_id')->nullable()->constrained('stay_units')->restrictOnDelete();
            $table->foreignId('stay_period_id')->constrained('stay_periods')->restrictOnDelete();
            $table->string('status', 20);
            $table->dateTime('starts_at');           // immutable snapshot of the agreed stay
            $table->dateTime('ends_at');
            $table->json('terms_snapshot')->nullable(); // period/unit names, local times, timezone, capacity, booking terms
            $table->decimal('price', 10, 2)->default(0);
            $table->string('currency', 3)->default('EGP');
            $table->dateTime('hold_expires_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('checked_out_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('booking_reference', 32)->unique();
            $table->string('voucher_token', 64)->unique();
            $table->string('source', 20)->default('checkout'); // checkout | legacy_import | admin
            $table->string('legacy_reference')->nullable();     // original ticket numbers etc. for imported records
            $table->unsignedBigInteger('source_event_ticket_id')->nullable();
            $table->dateTime('voucher_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['order_item_id', 'unit_index']); // one fulfilment per source item and unit index (imports included)
            $table->index(['stay_unit_id', 'status', 'starts_at', 'ends_at']);
            $table->index(['event_id', 'status']);
            $table->index('order_id');
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
            $table->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
        });

        Schema::create('stay_activity', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->unsignedBigInteger('stay_reservation_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('action', 64);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['event_id', 'action']);
            $table->index('stay_reservation_id');
            $table->foreign('stay_reservation_id')->references('id')->on('stay_reservations')->restrictOnDelete();
        });

        // Reviewed mapping of a legacy (standard-event) product to the new listing. Unique per listing + source product.
        Schema::create('stay_source_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();          // accommodation listing
            $table->unsignedBigInteger('source_event_id');
            $table->unsignedBigInteger('source_event_ticket_id');
            $table->foreignId('stay_unit_type_id')->nullable()->constrained('stay_unit_types')->restrictOnDelete();
            $table->foreignId('stay_period_id')->nullable()->constrained('stay_periods')->restrictOnDelete(); // which stay it granted (null = unknown)
            $table->string('status', 20)->default('proposed'); // proposed | confirmed | rejected
            $table->json('snapshot')->nullable();               // name / price / status at discovery
            $table->string('source_fingerprint', 64)->nullable(); // drift detection
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('retired_at')->nullable();          // old offer withdrawn from NEW sales at cutover
            $table->string('status_before_retire', 20)->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'source_event_ticket_id']);
            $table->index('source_event_ticket_id');
        });

        // Per historical order item review decision (which stay a past buyer actually bought).
        Schema::create('stay_legacy_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->restrictOnDelete();
            $table->unsignedBigInteger('order_item_id');
            $table->string('decision', 20)->default('pending'); // pending | import | skip
            $table->foreignId('stay_period_id')->nullable()->constrained('stay_periods')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'order_item_id']);
            $table->foreign('order_item_id')->references('id')->on('order_items')->restrictOnDelete();
        });

        $this->permissions();
    }

    /** New permissions go only to roles that already manage events (and super-admin roles); nobody else gains anything. */
    private function permissions(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $new = ['accommodation.view', 'accommodation.manage', 'accommodation.operate', 'accommodation.cutover'];
        foreach ($new as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $id = fn (string $n) => Permission::where('name', $n)->where('guard_name', 'web')->value('id');
        $grant = function (string $from, array $to) use ($id) {
            $fromId = $id($from);
            if (! $fromId) {
                return;
            }
            foreach ($to as $name) {
                $toId = $id($name);
                foreach (DB::table('role_has_permissions')->where('permission_id', $fromId)->pluck('role_id') as $roleId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $toId, 'role_id' => $roleId]);
                }
            }
        };
        $grant('events.update', ['accommodation.view', 'accommodation.manage', 'accommodation.operate']);
        $grant('events.view', ['accommodation.view']);
        foreach (\Spatie\Permission\Models\Role::query()->get() as $role) {
            if (strtolower((string) preg_replace('/[^a-z0-9]/i', '', $role->name)) === 'superadmin' || $role->name === 'admin') {
                $role->givePermissionTo($new);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Deliberately conservative: stay history is never dropped by a rollback once it holds rows.
        foreach (['stay_legacy_decisions', 'stay_source_mappings', 'stay_activity', 'stay_reservations', 'stay_rates', 'stay_periods', 'stay_units', 'stay_unit_types'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new \RuntimeException("Refusing to drop non-empty table {$table}. Pause accommodation sales instead (see docs/accommodation-runbook.md).");
            }
        }
        foreach (['stay_legacy_decisions', 'stay_source_mappings', 'stay_activity', 'stay_reservations', 'stay_rates', 'stay_periods', 'stay_units', 'stay_unit_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('order_items', function (Blueprint $table) {
            if (Schema::hasColumn('order_items', 'item_type')) {
                $table->dropIndex(['item_type']);
                $table->dropColumn('item_type');
            }
        });
        Schema::table('events', function (Blueprint $table) {
            if (Schema::hasColumn('events', 'event_type')) {
                $table->dropForeign(['source_event_id']);
                $table->dropUnique(['setup_key']);
                $table->dropIndex(['event_type']);
                $table->dropIndex(['source_event_id']);
                $table->dropColumn(['event_type', 'source_event_id', 'setup_key', 'timezone', 'booking_terms', 'stay_sales_paused_at']);
            }
        });
    }
};
