<?php

namespace App\Console\Commands;

use App\Models\AccountDeletionRequest;
use App\Services\Account\AccountDeletionService;
use App\Services\Notifications\AdminNotifier;
use Illuminate\Console\Command;

/**
 * Daily escalation: account-deletion requests still open after the handling period (config account_deletion.handling_days)
 * raise ONE bell notification for the staff who process them, at most once a day per request, and each reminder is
 * recorded on the request. A request on hold is still counted once its follow-up date has passed.
 */
class RemindAccountDeletions extends Command
{
    protected $signature = 'account-deletions:remind';

    protected $description = 'Notify staff about account-deletion requests open longer than the handling period';

    public function handle(AdminNotifier $notifier, AccountDeletionService $service): int
    {
        $days = (int) config('account_deletion.handling_days', 30);
        $due = AccountDeletionRequest::query()->open()
            ->where('created_at', '<=', now()->subDays($days))
            ->where(fn ($q) => $q->whereNull('follow_up_at')->orWhere('follow_up_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('last_reminded_at')->orWhere('last_reminded_at', '<=', now()->subHours(23)))
            ->get();

        if ($due->isEmpty()) {
            $this->info('No overdue account-deletion requests.');

            return self::SUCCESS;
        }

        $notifier->accountDeletionsOverdue($due->count(), $days);
        foreach ($due as $request) {
            $request->forceFill(['last_reminded_at' => now()])->save();
            $service->event($request, 'reminder_sent', null, null, ['days' => $days]);
        }
        $this->info('Reminded staff about '.$due->count().' overdue request(s).');

        return self::SUCCESS;
    }
}
