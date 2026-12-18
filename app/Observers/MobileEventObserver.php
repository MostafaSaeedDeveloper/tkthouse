<?php

namespace App\Observers;

use App\Models\Event;
use App\Services\Mobile\Push\CustomerPushNotifier;

/** Customer push when an event's date, time or venue changes (queued; never affects saving the event). */
class MobileEventObserver
{
    public function updated(Event $event): void
    {
        if ($event->wasChanged(['event_date', 'end_date', 'event_time', 'location'])) {
            app(CustomerPushNotifier::class)->eventChanged($event);
        }
    }
}
