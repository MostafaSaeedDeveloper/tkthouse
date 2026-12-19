<?php

namespace App\Console\Commands;

use App\Services\Accommodation\StayInventory;
use Illuminate\Console\Command;

/** Housekeeping only: lapsed holds already stop blocking units at their expiry time, with or without this task. */
class ExpireStayHolds extends Command
{
    protected $signature = 'accommodation:expire-holds';

    protected $description = 'Mark lapsed accommodation holds as expired (audit trail; availability never depends on this task).';

    public function handle(StayInventory $inventory): int
    {
        $this->info('Expired holds: '.$inventory->expireLapsedHolds());

        return self::SUCCESS;
    }
}
