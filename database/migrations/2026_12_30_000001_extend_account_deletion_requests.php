<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Account deletion management (docs/mobile/14-account-deletion.md). ADDITIVE ONLY:
 *  - new nullable columns on account_deletion_requests (review workflow, hold/follow-up, result, notifications)
 *  - new table account_deletion_request_events (audit trail of every customer and staff action)
 *  - new permissions account-deletions.view / account-deletions.process, granted to the "admin" role and
 *    super-admin roles only (other roles get them only when an administrator grants them).
 * No existing row or column is changed.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['account-deletions.view', 'account-deletions.process'];

    public function up(): void
    {
        Schema::table('account_deletion_requests', function (Blueprint $table) {
            $table->char('email_hash', 64)->nullable()->after('email')->index();
            $table->string('platform', 16)->nullable()->after('source');          // web | android | ios
            $table->string('verification', 24)->nullable()->after('platform');    // email_code | app_session
            $table->string('locale', 8)->nullable()->after('verification');
            $table->foreignId('reviewer_id')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('review_started_at')->nullable()->after('reviewer_id');
            $table->foreignId('decided_by')->nullable()->after('review_started_at')->constrained('users')->nullOnDelete();
            $table->string('decision_code', 32)->nullable()->after('decided_by');
            $table->text('decision_note')->nullable()->after('decision_code');
            $table->text('hold_reason')->nullable()->after('decision_note');
            $table->timestamp('follow_up_at')->nullable()->after('hold_reason');
            $table->json('result')->nullable()->after('processed_at');
            $table->timestamp('customer_notified_at')->nullable()->after('result');
            $table->timestamp('last_reminded_at')->nullable()->after('customer_notified_at');
        });

        Schema::create('account_deletion_request_events', function (Blueprint $table) {
            $table->id();
            // Explicit name: Laravel's default (account_deletion_request_events_account_deletion_request_id_foreign, 68
            // chars) exceeds MySQL/MariaDB's 64-character identifier limit and the migration would fail there.
            $table->foreignId('account_deletion_request_id')->constrained(indexName: 'adr_events_request_id_fk')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete(); // null = the customer or the system
            $table->string('actor_type', 16);                                                // customer | staff | system
            $table->string('action', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->text('note')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (Role::query()->get() as $role) {
            $key = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $role->name));
            if ($key === 'admin' || $key === 'superadmin') {
                $role->givePermissionTo(self::PERMISSIONS);
            }
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('account_deletion_request_events');
        Schema::table('account_deletion_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewer_id');
            $table->dropConstrainedForeignId('decided_by');
            $table->dropIndex(['email_hash']);
            $table->dropColumn(['email_hash', 'platform', 'verification', 'locale', 'review_started_at', 'decision_code', 'decision_note',
                'hold_reason', 'follow_up_at', 'result', 'customer_notified_at', 'last_reminded_at']);
        });
    }
};
