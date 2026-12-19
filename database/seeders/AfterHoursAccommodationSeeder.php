<?php

namespace Database\Seeders;

use App\Services\Accommodation\AfterHoursPlan;
use Illuminate\Database\Seeder;

/**
 * Prepares the existing After Hours event (#38) for accommodation, in place. Explicit only — it is NOT called by DatabaseSeeder:
 *
 *   php artisan accommodation:after-hours --dry-run          (read-only preview)
 *   php artisan db:seed --class=AfterHoursAccommodationSeeder
 *
 * Transactional and idempotent; stops without changing anything if the event or its tickets cannot be verified.
 * See App\Services\Accommodation\AfterHoursPlan for exactly what it does and never does.
 */
class AfterHoursAccommodationSeeder extends Seeder
{
    public function run(AfterHoursPlan $plan): void
    {
        try {
            $result = $plan->apply();
        } catch (\RuntimeException $e) {
            $this->command?->error($e->getMessage());

            throw $e;
        }

        $this->command?->info('After Hours (#38) prepared for accommodation.');
        foreach ($result['applied'] ?: ['Nothing to change: already prepared. Administrator edits were kept.'] as $line) {
            $this->command?->line(' - '.$line);
        }
        $this->command?->line('');
        $this->command?->warn('Still to confirm in Events → Edit After Hours → Accommodation settings:');
        foreach ($result['report']['missing'] as $line) {
            $this->command?->line(' - '.$line);
        }
    }
}
