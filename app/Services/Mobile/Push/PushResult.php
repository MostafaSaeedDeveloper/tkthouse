<?php

namespace App\Services\Mobile\Push;

enum PushResult: string
{
    case Sent = 'sent';
    case InvalidToken = 'invalid_token'; // unregistered / malformed: the device row is invalidated
    case Retry = 'retry';                // 429 / 5xx / network: the job retries with backoff
    case Failed = 'failed';              // anything else (logged, not retried)
}
