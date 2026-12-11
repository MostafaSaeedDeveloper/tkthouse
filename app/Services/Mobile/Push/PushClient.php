<?php

namespace App\Services\Mobile\Push;

interface PushClient
{
    public function configured(): bool;

    public function send(string $deviceToken, PushMessage $message, ?string $locale = null): PushResult;
}
