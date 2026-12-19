<?php

namespace Tests\Feature\Mysql;

use App\Models\Event;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\StayReservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\DisposableRaceDatabase;
use Tests\Support\PreparesAfterHours;
use Tests\Support\StayFixtures;
use Tests\TestCase;

/**
 * Accommodation races with REAL concurrency: separate PHP processes, separate connections, committed rows, InnoDB row locks at
 * the server's actual isolation level. Synchronised overlap (see tests/Support/stay_concurrency_worker.php): the second process is
 * started while the first holds the locks, so it must wait and then decide on what the first committed (fresh read after the wait).
 *
 * DESTRUCTIVE: each test wipes the database (migrate:fresh). It runs only when explicitly opted in, and only after
 * Tests\Support\DisposableRaceDatabase has verified the booted configuration AND the live connection (disposable *_race / *_test
 * database on loopback, dedicated account limited to that database, testing environment, no cached config, no DB_URL, array
 * cache). On any doubt it refuses before the reset. Never point it at live or staging data. See docs/accommodation/README.md.
 *
 *   STAY_RACE_TESTS=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3317 DB_DATABASE=tkt_stay_race DB_USERNAME=race DB_PASSWORD=... \
 *     php artisan test tests/Feature/Mysql/StayConcurrencyMysqlTest.php
 *
 * SQLite / sequential tests do not establish these results.
 */
class StayConcurrencyMysqlTest extends TestCase
{
    use PreparesAfterHours;

    protected function setUp(): void
    {
        if (getenv(DisposableRaceDatabase::OPT_IN) !== '1') {
            $this->markTestSkipped('Accommodation race tests are destructive: opt in with '.DisposableRaceDatabase::OPT_IN.'=1 on a disposable MySQL/MariaDB database.');
        }
        parent::setUp(); // the application is booted: the guard checks the configuration that will really be used
        try {
            // A clean schema per test, only on a verified disposable database. (Not DatabaseMigrations: its teardown rollback is
            // refused by the accommodation migration's guard against dropping stay tables that hold data, which is intended.)
            DisposableRaceDatabase::resetIfSafe(DisposableRaceDatabase::facts($this->app), [DisposableRaceDatabase::class, 'probe'],
                fn () => $this->artisan('migrate:fresh', ['--force' => true])->run());
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());
        }
        Mail::fake();
        config(['payments.fake.enabled' => true]);
        PaymentMethod::updateOrCreate(['code' => 'fake_card'], ['name' => 'Fake', 'provider' => 'fake', 'is_active' => true, 'config' => []]);
    }

    /** @param list<list<string>> $jobs [op, role, ...args]; returns one output line per job */
    private function race(array $jobs, bool $releaseTogether = false): array
    {
        $dir = sys_get_temp_dir().'/stay-race-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $procs = [];
        foreach ($jobs as $i => [$op, $role]) {
            $cmd = array_merge([PHP_BINARY, base_path('tests/Support/stay_concurrency_worker.php'), $op, $dir, $role], array_map('strval', array_slice($jobs[$i], 2)));
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_merge(getenv(), ['PAYMENTS_FAKE_ENABLED' => 'true', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync']));
            $procs[$i] = [$procs[$i], $pipes];
            if ($i === 0 && ! $releaseTogether) {
                usleep(50_000);
            }
        }
        if ($releaseTogether) {
            usleep(800_000); // every process booted and waiting
            touch($dir.'/go');
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $out[$i] = trim(stream_get_contents($pipes[1]).stream_get_contents($pipes[2]));
            proc_close($p);
        }
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);

        return $out;
    }

    private function waited(string $line): int
    {
        return preg_match('/waited_ms=(\d+)/', $line, $m) ? (int) $m[1] : -1;
    }

    private function blockingOn(int $periodStartUnitTypeId, $l, string $periodKey = 'n1'): int
    {
        return StayReservation::where('stay_unit_type_id', $periodStartUnitTypeId)
            ->where('starts_at', '<', $l[$periodKey]->ends_at)->where('ends_at', '>', $l[$periodKey]->starts_at)
            ->whereIn('status', StayReservation::BLOCKING)->count();
    }

    public function test_two_checkouts_for_the_last_unit_overlap_and_only_one_wins(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();

        $out = $this->race([
            ['stay-checkout', 'first', $l['event']->id, $l['n1']->id, $l['hut']->id, $u1->id],
            ['stay-checkout', 'second', $l['event']->id, $l['full']->id, $l['hut']->id, $u2->id], // overlapping interval
        ]);

        $this->assertStringStartsWith('OK:', $out[0], $out[0]);
        $this->assertStringStartsWith('FAIL:', $out[1], $out[1]);
        $this->assertStringContainsString('fully booked', $out[1]);
        $this->assertGreaterThan(1000, $this->waited($out[1]), 'the second checkout did not wait for the first one\'s locks: '.$out[1]);
        $this->assertSame(1, StayReservation::whereIn('status', StayReservation::BLOCKING)->count());
        $this->assertSame(1, Order::count(), 'the losing checkout left no order behind');
    }

    public function test_many_checkouts_released_together_allocate_each_unit_once(): void
    {
        $l = StayFixtures::listing(['_huts' => 2]);
        $users = User::factory()->count(8)->create();

        $out = $this->race($users->map(fn ($u) => ['stay-checkout', 'go', $l['event']->id, $l['n1']->id, $l['hut']->id, $u->id])->all(), releaseTogether: true);

        $this->assertSame(2, collect($out)->filter(fn ($o) => str_starts_with($o, 'OK:'))->count(), implode("\n", $out));
        $this->assertSame(2, StayReservation::whereIn('status', StayReservation::BLOCKING)->distinct()->count('stay_unit_id'));
        $this->assertSame(2, StayReservation::whereIn('status', StayReservation::BLOCKING)->count());
    }

    /** A paid order whose hold on the only hut lapsed: returns the order. */
    private function lapsedPaidOrder(array $l): Order
    {
        $order = StayFixtures::order($l['event'], 'pending_payment', []);
        $item = $order->items()->create(['event_id' => $l['event']->id, 'ticket_name' => 'Hut · Night 1', 'ticket_price' => 2000, 'quantity' => 1, 'line_total' => 2000, 'item_type' => 'stay',
            'holder_name' => 'H', 'holder_email' => 'h@example.test', 'holder_phone' => '+201000000001']);
        $rate = \App\Models\StayRate::where('stay_unit_type_id', $l['hut']->id)->where('stay_period_id', $l['n1']->id)->first();
        DB::transaction(fn () => app(\App\Services\Accommodation\StayInventory::class)->holdForOrder($order, $l['event'], $l['n1'], [['type' => $l['hut'], 'item' => $item, 'unit_index' => 1, 'rate' => $rate]], now()->subMinute()));
        $order->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();

        return $order;
    }

    public function test_late_settlement_first_then_a_new_checkout_is_refused(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $late = $this->lapsedPaidOrder($l);
        $u = User::factory()->create();

        $out = $this->race([['settle', 'first', $late->id], ['stay-checkout', 'second', $l['event']->id, $l['n1']->id, $l['hut']->id, $u->id]]);

        $this->assertStringContainsString('"reacquired":1', $out[0], $out[0]);
        $this->assertStringStartsWith('FAIL:', $out[1], $out[1]);
        $this->assertGreaterThan(1000, $this->waited($out[1]), $out[1]);
        $this->assertSame(1, $this->blockingOn($l['hut']->id, $l));
        $this->assertSame(StayReservation::CONFIRMED, StayReservation::where('order_id', $late->id)->value('status'));
    }

    public function test_a_new_checkout_first_then_the_late_settlement_goes_to_review(): void
    {
        $l = StayFixtures::listing(['_huts' => 1]);
        $late = $this->lapsedPaidOrder($l);
        $u = User::factory()->create();

        $out = $this->race([['stay-checkout', 'first', $l['event']->id, $l['n1']->id, $l['hut']->id, $u->id], ['settle', 'second', $late->id]]);

        $this->assertStringStartsWith('OK:', $out[0], $out[0]);
        $this->assertStringContainsString('"conflicts":1', $out[1], $out[1]);
        $this->assertGreaterThan(1000, $this->waited($out[1]), $out[1]);
        $this->assertSame(1, $this->blockingOn($l['hut']->id, $l));
        $this->assertSame(StayReservation::CONFLICT, StayReservation::where('order_id', $late->id)->value('status'));
        $this->assertNull(StayReservation::where('order_id', $late->id)->value('stay_unit_id'));
    }

    /** After Hours fixture reviewed and applied, ready for activation. */
    private function readyCutover(): array
    {
        $ah = StayFixtures::afterHours();
        $admin = $this->staffWith(['accommodation.view', 'accommodation.manage', 'accommodation.cutover']);
        $listing = $this->prepareListing();
        $this->makeReady($listing, $admin);
        $this->reviewAll($listing, $admin);
        $this->cutover()->applyLegacy($listing, $admin);
        $this->assertSame([], app(\App\Services\Accommodation\StaySetup::class)->readiness($listing->fresh())['blocking']);

        return [$ah, $listing, $admin];
    }

    public function test_cutover_first_then_a_legacy_checkout_of_the_old_product_is_refused(): void
    {
        [$ah, $listing, $admin] = $this->readyCutover();
        $buyer = User::factory()->create();
        $orders = Order::count();

        $out = $this->race([['activate', 'first', $listing->id, $admin->id], ['legacy-checkout', 'second', $ah['source']->id, $ah['stay']['hut']->id, $buyer->id]]);

        $this->assertStringStartsWith('OK:retired=', $out[0], $out[0]);
        $this->assertStringStartsWith('FAIL:', $out[1], $out[1]);
        $this->assertGreaterThan(1000, $this->waited($out[1]), $out[1]);
        $this->assertSame($orders, Order::count(), 'no order was created through the retired offer');
        $this->assertSame('active', $listing->fresh()->status);
        $this->assertSame('inactive', $ah['stay']['hut']->fresh()->status);
    }

    public function test_a_legacy_checkout_first_then_the_cutover_sees_the_unreviewed_sale_and_stops(): void
    {
        [$ah, $listing, $admin] = $this->readyCutover();
        $buyer = User::factory()->create();

        $out = $this->race([['legacy-checkout', 'first', $ah['source']->id, $ah['stay']['hut']->id, $buyer->id], ['activate', 'second', $listing->id, $admin->id]]);

        $this->assertStringStartsWith('OK:', $out[0], $out[0]);
        $this->assertStringStartsWith('FAIL:', $out[1], $out[1]);
        $this->assertStringContainsString('no reviewed decision', $out[1]);
        $this->assertGreaterThan(1000, $this->waited($out[1]), $out[1]);
        $this->assertSame('draft', $listing->fresh()->status, 'the listing did not open with an unreviewed old sale');
        $this->assertSame('active', $ah['stay']['hut']->fresh()->status);
        $newLine = OrderItem::where('event_ticket_id', $ah['stay']['hut']->id)->latest('id')->first();
        $this->assertSame(0, StayReservation::where('order_item_id', $newLine->id)->count());
    }
}
