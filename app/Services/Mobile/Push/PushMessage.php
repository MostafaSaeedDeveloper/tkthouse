<?php

namespace App\Services\Mobile\Push;

/** What a customer sees: a short title/body and the in-app route the tap opens. No secrets, no payment data. */
final class PushMessage
{
    /** @param array<string, string> $data */
    public function __construct(
        public readonly string $type,
        public readonly string $title,
        public readonly string $body,
        public readonly string $route,
        public readonly array $data = [],
        public readonly string $channel = 'transactional',
    ) {
    }

    /** @return array<string, string> FCM `data` (strings only). */
    public function payloadData(): array
    {
        return ['type' => $this->type, 'route' => $this->route, 'channel' => $this->channel] + array_map('strval', $this->data);
    }
}
