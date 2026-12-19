<?php

namespace App\Console\Commands;

use App\Services\Accommodation\AfterHoursPlan;
use Illuminate\Console\Command;

/** Read-only preview of what AfterHoursAccommodationSeeder would do. Never writes. */
class AfterHoursAccommodationPreview extends Command
{
    protected $signature = 'accommodation:after-hours {--dry-run : Show the preview (this command never writes)}';

    protected $description = 'Preview how the existing After Hours event (#38) will be prepared for accommodation (read-only)';

    public function handle(AfterHoursPlan $plan): int
    {
        if (! $this->option('dry-run')) {
            $this->warn('This command only previews. Run it with --dry-run; to apply: php artisan db:seed --class=AfterHoursAccommodationSeeder');

            return self::INVALID;
        }

        $r = $plan->inspect();
        $this->info('After Hours accommodation — DRY RUN (no changes are written)');

        $this->section('Verified event');
        if ($e = $r['event']) {
            $this->table(['ID', 'Name', 'Slug', 'Venue', 'Start', 'End', 'Status', 'Type', 'Selector'], [[
                $e['id'], $e['name'], $e['slug'], $e['location'], $e['start'], $e['end'], $e['status'], $e['event_type'] ?: 'standard', $e['selector_enabled'] ? 'on' : 'off',
            ]]);
        }
        $this->line($r['already_prepared'] ? 'Already prepared once: a new run only fills empty values and keeps administrator edits.' : 'Not prepared yet.');

        $this->section('Existing products and proposed classification');
        $this->table(['ID', 'Name (as stored)', 'Event', 'Price', 'Max/order', 'Status', 'Category now', 'Proposed', 'Guests'], array_map(fn ($p) => [
            $p['id'], $p['name'], $p['event_id'], number_format($p['price'], 2), $p['max_per_order'], $p['status'], $p['category'] ?: 'admission', $p['proposed'], $p['guests'] ?? '',
        ], $r['products']));

        $this->section('Existing sales quantities (linked order items, by order status)');
        $rows = [];
        foreach ($r['sales'] as $id => $s) {
            $rows[] = [$id, collect($s['by_status'])->map(fn ($q, $st) => "{$st}: {$q}")->implode(', ') ?: '—', $s['deleted_orders'], $s['text_matched_unlinked'], $s['issued_tickets']];
        }
        $this->table(['Ticket', 'Sold by status', 'In deleted orders', 'Unlinked text matches', 'Issued tickets'], $rows);

        $this->section('Existing accommodation commitments');
        $this->table(['Ticket', 'Live units without a stay', 'Items with a stay'], collect($r['commitments'])->map(fn ($c, $id) => [$id, $c['live_without_stay'], $c['items_with_stay']])->values()->all());

        $this->list('Ambiguous historical records', $r['ambiguous'], 'None found.');
        $this->list('Proposed changes', $r['changes']);
        $this->list('Missing configuration (administrator to confirm in the event editor)', $r['missing']);
        $this->list('Blocking issues', $r['blocking'], 'None. The seeder can be run.');

        return $r['blocking'] ? self::FAILURE : self::SUCCESS;
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    private function list(string $title, array $lines, ?string $empty = null): void
    {
        $this->section($title);
        foreach ($lines ?: [$empty ?? '—'] as $line) {
            $this->line(' - '.$line);
        }
    }
}
