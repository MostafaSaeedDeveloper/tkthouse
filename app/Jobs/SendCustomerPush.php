<?php

namespace App\Jobs;

use App\Models\MobileDevice;
use App\Models\MobileNotificationPreference;
use App\Models\MobilePushDelivery;
use App\Models\User;
use App\Services\Mobile\Push\PushClient;
use App\Services\Mobile\Push\PushMessage;
use App\Services\Mobile\Push\PushResult;
use App\Services\Mobile\Push\PushTexts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Delivers ONE customer notification (identified by $key) to all of the customer's active devices, at most once per device:
 * the mobile_push_deliveries row (unique user + key) remembers which devices already got it, so retries, repeated status
 * changes and duplicate gateway callbacks never push twice. Invalid tokens are invalidated; transient failures retry.
 * Needs a queue worker for the `push` queue (config/push.php).
 */
class SendCustomerPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /**
     * @param  array<string, string>  $vars  texts (order number, event name)
     * @param  array<string, string>  $data  extra non-sensitive data for the app
     */
    public function __construct(
        public int $userId,
        public string $key,
        public string $type,
        public string $route,
        public array $vars = [],
        public string $category = 'transactional',
        public array $data = [],
    ) {
        $this->onQueue(config('push.queue', 'push'));
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(PushClient $client): void
    {
        $user = User::query()->find($this->userId);
        if (! $user || ! self::mayNotify($user, $this->category) || ! $client->configured()) {
            return;
        }

        $delivery = MobilePushDelivery::query()->firstOrCreate(
            ['user_id' => $user->id, 'key' => $this->key],
            ['type' => $this->type, 'status' => 'pending', 'sent_device_ids' => []]
        );
        if ($delivery->status === 'sent') {
            return;
        }

        $done = $delivery->sent_device_ids ?? [];
        $retry = false;
        $lastError = null;

        foreach (MobileDevice::query()->active()->where('user_id', $user->id)->get() as $device) {
            if (in_array($device->id, $done, true)) {
                continue;
            }
            [$title, $body] = PushTexts::for($this->type, $this->vars, $device->locale);
            $result = $client->send($device->token, new PushMessage($this->type, $title, $body, $this->route, $this->data, $this->category));

            if ($result === PushResult::Sent) {
                $done[] = $device->id;
            } elseif ($result === PushResult::InvalidToken) {
                $device->forceFill(['invalidated_at' => now()])->save();
            } elseif ($result === PushResult::Retry) {
                $retry = true;
                $lastError = 'transient';
            } else {
                $lastError = 'rejected';
            }
        }

        $done = array_values(array_unique($done));
        $delivery->forceFill([
            'sent_device_ids' => $done,
            'sent_count' => count($done),
            'failed_count' => $delivery->failed_count + ($lastError ? 1 : 0),
            'status' => $retry ? 'retrying' : ($done ? 'sent' : 'failed'),
            'last_error' => $lastError,
        ])->save();

        if ($retry && $this->job) {
            $this->release($this->backoff()[min(max($this->attempts() - 1, 0), 3)]);
        }
    }

    /** Retries exhausted (or an unexpected error): the delivery row records it; no exception reaches the website. */
    public function failed(?\Throwable $e = null): void
    {
        MobilePushDelivery::query()->where('user_id', $this->userId)->where('key', $this->key)->where('status', '!=', 'sent')
            ->update(['status' => 'failed', 'last_error' => mb_substr((string) ($e?->getMessage() ?? 'retries exhausted'), 0, 500)]);
    }

    /** Consent + environment allowlist (staging lists only synthetic QA accounts). */
    public static function mayNotify(User $user, string $category): bool
    {
        if (! config('push.enabled')) {
            return false;
        }
        // No push to deactivated accounts, or while the customer has asked for their account to be deleted.
        if ($user->is_active === false || \App\Services\Account\AccountDeletionService::hasOpenRequest($user)) {
            return false;
        }
        $allowed = trim((string) config('push.allowed_emails', 'none'));
        if ($allowed !== '*') {
            $list = array_filter(array_map(fn ($e) => mb_strtolower(trim($e)), explode(',', $allowed)), fn ($e) => $e !== '' && $e !== 'none');
            if (! in_array(mb_strtolower((string) $user->email), $list, true)) {
                return false;
            }
        }
        $prefs = MobileNotificationPreference::for($user);

        return match ($category) {
            'transactional' => $prefs->transactional,
            'reminders' => $prefs->transactional && $prefs->event_reminders,
            'marketing' => $prefs->marketing,
            default => false,
        };
    }
}
