<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\User;
use App\Services\Accommodation\StayCutover;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * After Hours → Forgotten Island accommodation listing.
 *
 *   php artisan accommodation:after-hours --dry-run                 preview / reconciliation plan, ZERO writes
 *   php artisan accommodation:after-hours                           safe draft preparation (same as the dedicated seeder)
 *   php artisan accommodation:after-hours --report                  read-only reconciliation report of the prepared listing
 *   php artisan accommodation:after-hours --apply-legacy --actor=EMAIL   attach REVIEWED historical bookings to inventory
 *   php artisan accommodation:after-hours --activate --actor=EMAIL       explicit cutover (also available in the admin UI)
 *   php artisan accommodation:after-hours --pause --actor=EMAIL          stop new stay sales now
 *
 * Source selection: --source=<slug> (default after-hours) and/or --source-id=<verified id>. Missing or ambiguous => no writes.
 */
class AfterHoursAccommodation extends Command
{
    protected $signature = 'accommodation:after-hours
        {--dry-run : Show what would happen; write nothing}
        {--source= : Source event slug (default from config: after-hours)}
        {--source-id= : Verified source event id}
        {--report : Print the reconciliation report of the prepared listing (read-only)}
        {--apply-legacy : Apply reviewed historical decisions to inventory}
        {--activate : Run the cutover for this listing}
        {--pause : Pause new stay sales on this listing}
        {--actor= : E-mail of the authorised staff user performing a write step}
        {--json : Print the report as JSON}';

    protected $description = 'Prepare, review and cut over the After Hours accommodation listing (safe, idempotent, dry-run capable).';

    public function handle(StayCutover $cutover): int
    {
        $slug = $this->option('source') ?: config('accommodation.after_hours.source_slug');
        $sourceId = $this->option('source-id') ? (int) $this->option('source-id') : null;

        if ($this->option('report') || $this->option('apply-legacy') || $this->option('activate') || $this->option('pause')) {
            $listing = Event::query()->where('setup_key', config('accommodation.after_hours.setup_key'))->first();
            if (! $listing) {
                $this->error('No prepared listing yet. Run the dry run, then the preparation step first.');

                return self::FAILURE;
            }
            if ($this->option('report')) {
                return $this->out($cutover->report($listing));
            }
            $actor = $this->actor($this->option('activate') ? 'accommodation.cutover' : 'accommodation.manage');
            if (! $actor) {
                return self::FAILURE;
            }
            try {
                if ($this->option('apply-legacy')) {
                    return $this->out($cutover->applyLegacy($listing, $actor));
                }
                if ($this->option('activate')) {
                    return $this->out($cutover->activate($listing, $actor) + ['activated' => true]);
                }
                app(\App\Services\Accommodation\StaySetup::class)->pause($listing, $actor, 'console');

                return $this->out(['paused' => true]);
            } catch (ValidationException $e) {
                $this->error('Blocked:');
                foreach (collect($e->errors())->flatten() as $m) {
                    $this->line('  - '.$m);
                }

                return self::FAILURE;
            }
        }

        $report = $cutover->prepare($slug, $sourceId, (bool) $this->option('dry-run'));
        $this->out($report);

        return $report['blocked'] !== [] ? self::FAILURE : self::SUCCESS;
    }

    private function actor(string $permission): ?User
    {
        $user = $this->option('actor') ? User::query()->where('email', $this->option('actor'))->first() : null;
        if (! $user || ! $user->can($permission)) {
            $this->error("--actor must be the e-mail of a staff user with the {$permission} permission.");

            return null;
        }

        return $user;
    }

    private function out(array $report): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        if (isset($report['dry_run'])) {
            $this->info($report['dry_run'] ? 'DRY RUN — nothing was written.' : 'Draft preparation finished.');
            if (isset($report['source'])) {
                $this->line("Source: #{$report['source']['id']} /events/{$report['source']['slug']} — {$report['source']['name']} · {$report['source']['dates']} · {$report['source']['venue']}");
            }
            if (! empty($report['candidates'])) {
                $this->table(['Product #', 'Name', 'List price', 'Now', 'Max/order', 'Status', 'Suggests', 'Qty by order status'],
                    collect($report['candidates'])->map(fn ($c) => [$c['ticket_id'], $c['name'], number_format($c['price'], 2), number_format($c['current_price'], 2), $c['max_per_order'] ?? '—', $c['status'], $c['suggested'],
                        collect($c['evidence']['quantity_by_status'])->map(fn ($q, $s) => "$s:$q")->implode(' ') ?: 'no sales'])->all());
            }
            foreach (['created', 'reused', 'skipped', 'changed', 'ambiguous', 'blocked', 'warnings'] as $k) {
                foreach ($report[$k] ?? [] as $line) {
                    $this->line(str_pad(strtoupper($k), 10).' '.$line);
                }
            }
            if (isset($report['totals'])) {
                $this->line('Totals: '.collect($report['totals'])->map(fn ($n, $k) => "$k=$n")->implode(', '));
            }

            return self::SUCCESS;
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
