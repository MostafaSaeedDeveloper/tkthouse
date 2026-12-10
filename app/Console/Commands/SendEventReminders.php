<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Services\Mobile\Push\CustomerPushNotifier;
use Illuminate\Console\Command;

/** Queues "your event is coming up" pushes for events starting within the reminder window (once per event date). */
class SendEventReminders extends Command
{
    protected $signature = 'mobile:event-reminders';

    protected $description = 'Queue push reminders for events starting soon (customer app; no-op while push is off)';

    public function handle(CustomerPushNotifier $notifier): int
    {
        if (! config('push.enabled')) {
            $this->info('Push is disabled; nothing to do.');

            return self::SUCCESS;
        }
        $until = now()->addHours((int) config('push.reminder_hours_before', 24));
        $queued = 0;
        Event::query()->where('status', '!=', Event::ARCHIVED)
            ->whereBetween('event_date', [now()->toDateString(), $until->toDateString()])
            ->each(function (Event $event) use ($notifier, &$queued) {
                $queued += $notifier->eventReminder($event);
            });
        $this->info("Queued $queued reminder(s).");

        return self::SUCCESS;
    }
}
