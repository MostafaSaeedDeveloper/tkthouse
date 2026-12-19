<?php

namespace Tests\Feature\Mysql;

use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\Support\BuildsAccommodation;
use Tests\TestCase;

/**
 * Accommodation inventory under real concurrency (separate PHP processes, committed rows, InnoDB row locks). MySQL/MariaDB only:
 *   DB_CONNECTION=mysql DB_DATABASE=tkt_test ... php artisan test --filter=AccommodationConcurrencyMysqlTest
 */
class AccommodationConcurrencyMysqlTest extends TestCase
{
    use BuildsAccommodation, DatabaseMigrations;

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('Concurrency tests need MySQL/MariaDB (DB_CONNECTION=mysql).');
        }
        parent::setUp();
        \App\Models\PaymentMethod::updateOrCreate(['code' => 'fake_card'], ['name' => 'Fake', 'provider' => 'fake', 'is_active' => true, 'config' => []]);
    }

    private function spawn(array $jobs): array
    {
        $procs = [];
        foreach ($jobs as $i => $argv) {
            $p = proc_open(array_merge([PHP_BINARY, base_path('tests/Support/concurrency_worker.php')], $argv), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['PAYMENTS_FAKE_ENABLED' => 'true']));
            $procs[$i] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $out[$i] = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            proc_close($p);
        }

        return $out;
    }

    public function test_the_last_units_are_sold_once_across_overlapping_stays(): void
    {
        $this->buildAccommodationEvent(['requires_booking_approval' => false], 3);
        $user = User::factory()->create();
        // 3 huts; 8 buyers race: Night 1, Night 2 and Full Stay all compete (Full Stay overlaps both nights).
        $jobs = [];
        foreach (range(1, 8) as $i) {
            $period = [$this->night1, $this->night2, $this->fullStay][$i % 3];
            $jobs[] = ['sell-stay', (string) $this->accEvent->id, (string) $this->hut->id, (string) $period->id, (string) $user->id, '1'];
        }
        $out = $this->spawn($jobs);

        foreach ($out as $line) {
            $this->assertMatchesRegularExpression('/^(OK:\d+|INVALID:.+)$/', $line, $line);
        }
        $inventory = app(\App\Services\Accommodation\AccommodationInventory::class);
        foreach ([$this->night1, $this->night2, $this->fullStay] as $p) {
            $this->assertGreaterThanOrEqual(0, $inventory->available($this->hut->fresh(), $p), "never oversold for {$p->name}");
        }
        $sold = OrderItem::query()->where('event_ticket_id', $this->hut->id)->get();
        $night1Load = $sold->filter(fn ($i) => in_array($i->accommodation_period_id, [$this->night1->id, $this->fullStay->id], true))->count();
        $night2Load = $sold->filter(fn ($i) => in_array($i->accommodation_period_id, [$this->night2->id, $this->fullStay->id], true))->count();
        $this->assertLessThanOrEqual(3, $night1Load);
        $this->assertLessThanOrEqual(3, $night2Load);
        $this->assertGreaterThan(0, $sold->count());
    }

    public function test_a_multi_unit_request_is_all_or_nothing_under_contention(): void
    {
        $this->buildAccommodationEvent(['requires_booking_approval' => false], 5);
        $user = User::factory()->create();
        $out = $this->spawn(array_map(fn () => ['sell-stay', (string) $this->accEvent->id, (string) $this->hut->id, (string) $this->night1->id, (string) $user->id, '3'], range(1, 4)));

        $ok = count(array_filter($out, fn ($l) => str_starts_with($l, 'OK:')));
        $this->assertSame(1, $ok, implode("\n", $out)); // 5 units: only one order of 3 fits, never a partial 2
        $this->assertSame(3, OrderItem::query()->where('event_ticket_id', $this->hut->id)->count());
    }
}
