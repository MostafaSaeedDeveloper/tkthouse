<?php

namespace Tests\Feature\Mysql;

use App\Models\ScanLog;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/**
 * Two (or more) scanners admitting the SAME ticket at the same moment: separate PHP processes, committed rows, InnoDB row
 * locks. Exactly one may succeed. Runs only against MySQL/MariaDB:
 *   DB_CONNECTION=mysql DB_DATABASE=tkt_test ... php artisan test --filter=ScannerConcurrencyMysqlTest
 */
class ScannerConcurrencyMysqlTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql') {
            $this->markTestSkipped('Concurrency tests need MySQL/MariaDB (DB_CONNECTION=mysql).');
        }
        parent::setUp();
    }

    /** @param list<list<string>> $jobs */
    private function spawn(array $jobs): array
    {
        $procs = [];
        foreach ($jobs as $i => $argv) {
            $cmd = array_merge([PHP_BINARY, base_path('tests/Support/concurrency_worker.php')], $argv);
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
            $procs[$i] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $out[$i] = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            proc_close($p);
        }

        return $out;
    }

    private function ticket(string $status = 'not_checked_in'): Ticket
    {
        return Ticket::create([
            'ticket_number' => (string) random_int(10000000000, 99999999999), 'name' => 'Race Night - GA', 'status' => $status,
            'holder_name' => 'Synthetic Holder', 'qr_payload' => null,
        ]);
    }

    public function test_many_scanners_racing_on_one_ticket_admit_it_exactly_once(): void
    {
        $ticket = $this->ticket();
        $staff = User::factory()->create();

        $out = $this->spawn(array_map(fn () => ['checkin', (string) $ticket->id, (string) $staff->id], range(1, 8)));

        $this->assertSame(1, collect($out)->filter(fn ($l) => $l === 'OK:admitted')->count(), implode(' / ', $out));
        $this->assertSame(7, collect($out)->filter(fn ($l) => $l === 'OK:already_checked_in')->count(), implode(' / ', $out));
        $this->assertSame('checked_in', $ticket->fresh()->status);
        $this->assertSame(1, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update')->count());
        $this->assertSame(7, ScanLog::where('ticket_id', $ticket->id)->where('action', 'status_update_rejected_duplicate')->count());
    }

    public function test_racing_scanners_never_admit_a_staff_canceled_ticket(): void
    {
        $ticket = $this->ticket('canceled');
        $staff = User::factory()->create();

        $out = $this->spawn(array_map(fn () => ['checkin', (string) $ticket->id, (string) $staff->id], range(1, 6)));

        $this->assertSame(6, collect($out)->filter(fn ($l) => $l === 'OK:canceled')->count(), implode(' / ', $out));
        $this->assertSame('canceled', $ticket->fresh()->status);
    }
}
