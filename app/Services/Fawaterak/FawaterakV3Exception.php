<?php

namespace App\Services\Fawaterak;

use RuntimeException;

/** A Fawaterk API v3 call failed. The message is safe to show staff and to log: it never contains credentials or raw response bodies. */
class FawaterakV3Exception extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null, public readonly bool $definitive = false)
    {
        parent::__construct($message);
    }
}
