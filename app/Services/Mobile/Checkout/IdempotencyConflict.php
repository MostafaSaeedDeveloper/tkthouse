<?php

namespace App\Services\Mobile\Checkout;

/** The Idempotency-Key was already used for a different order request. */
class IdempotencyConflict extends \RuntimeException
{
}
