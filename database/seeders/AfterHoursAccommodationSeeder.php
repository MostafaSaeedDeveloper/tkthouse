<?php

namespace Database\Seeders;

use App\Services\Accommodation\StayCutover;
use Illuminate\Database\Seeder;

/**
 * Dedicated, explicitly-run setup seeder (NOT part of DatabaseSeeder / migrations):
 *
 *   php artisan db:seed --class=AfterHoursAccommodationSeeder
 *
 * Prepares (or reuses) the single DRAFT “Forgotten Island” accommodation listing linked to the verified After Hours event:
 * unit types from the discovered products, draft periods, proposed product mappings. Repeat-safe and edit-preserving. It never
 * publishes, opens sales, allocates units, touches After Hours, its tickets, orders or scanner, or contacts anyone.
 * Source override: STAY_AFTER_HOURS_SOURCE_SLUG, or use the command with --source-id for a verified id.
 */
class AfterHoursAccommodationSeeder extends Seeder
{
    public function run(): void
    {
        $report = app(StayCutover::class)->prepare(config('accommodation.after_hours.source_slug'), null, false);

        foreach (['created', 'reused', 'changed', 'ambiguous', 'blocked', 'warnings'] as $k) {
            foreach ($report[$k] ?? [] as $line) {
                $this->command?->line(str_pad(strtoupper($k), 10).' '.$line);
            }
        }
        if ($report['blocked'] !== []) {
            $this->command?->error('Nothing was written: the source event could not be verified.');

            return;
        }
        $this->command?->info('Draft listing prepared. Next: review it in Dashboard → Accommodation → Setup & review.');
    }
}
