<?php

/**
 * Child process for StayConcurrencyMysqlTest: ONE real accommodation operation against the shared, committed MySQL/MariaDB test
 * database, started in its own PHP process (own connection, own transaction).
 *
 *   php stay_concurrency_worker.php <op> <barrier-dir> <role> [args...]
 *
 * Synchronised overlap: role "first" opens a transaction, takes the SAME row locks the operation takes first (the listing row for a
 * stay checkout, the stay units for a settlement, the source event for a ticket checkout or a cutover), writes "<dir>/locked", holds
 * the locks for HOLD_MS, then runs the real operation inside that transaction and commits. Role "second" waits for "<dir>/locked",
 * then runs its real operation at once: it must wait on the row locks and decide on what the first one committed. Role "go" waits
 * for "<dir>/go" (all workers released together, no artificial lock).
 *
 * Output: "OK:<detail>" or "FAIL:<message>", then "|waited_ms=<n>".
 */

use App\Models\Event;
use App\Models\Order;
use App\Models\StayUnit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[$script, $op, $dir, $role] = array_pad(array_slice($argv, 0, 4), 4, null);
$args = array_slice($argv, 4);
const HOLD_MS = 1500;

// Same guard as the test itself, on this process's own booted configuration and live connection (nothing is reset here).
try {
    \Tests\Support\DisposableRaceDatabase::resetIfSafe(\Tests\Support\DisposableRaceDatabase::facts($app), [\Tests\Support\DisposableRaceDatabase::class, 'probe'], fn () => null);
} catch (RuntimeException $e) {
    fwrite(STDOUT, 'FAIL:'.str_replace("\n", ' ', $e->getMessage()));
    exit(2);
}

$waitFor = function (string $file): void {
    $deadline = microtime(true) + 30;
    while (! file_exists($file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier timeout: '.$file);
        }
        usleep(2000);
    }
};

$stayUnits = function (Event $listing, int $period, array $units): array {
    $enc = rtrim(strtr(base64_encode(json_encode(['period' => $period, 'units' => $units])), '+/', '-_'), '=');

    return app(\App\Services\Accommodation\StaySelection::class)->fromEncoded($listing, $enc)['units'];
};
$buyer = ['first_name' => 'Race', 'last_name' => 'Buyer', 'email' => 'race@example.test', 'phone' => '+201000000009'];

// The real operations (exactly what the application runs), each returning a short detail string.
$ops = [
    // listing id, period id, unit type id, user id
    'stay-checkout' => function () use ($args, $stayUnits, $buyer) {
        [$listingId, $periodId, $typeId, $userId] = array_map('intval', $args);
        $listing = Event::findOrFail($listingId);
        $order = app(\App\Services\Checkout\OrderPlacementService::class)
            ->place(User::findOrFail($userId), $listing, collect($stayUnits($listing, $periodId, [$typeId => 1])), $buyer, [], null, 'fake_card');

        return 'order='.$order->id;
    },
    // order id (paid, holds lapsed)
    'settle' => function () use ($args) {
        $r = app(\App\Services\Accommodation\StayInventory::class)->confirmForPaidOrder(Order::findOrFail((int) $args[0]));

        return json_encode($r);
    },
    // source event id, ticket id, user id: a normal After Hours ticket checkout of an old accommodation product
    'legacy-checkout' => function () use ($args, $buyer) {
        [$eventId, $ticketId, $userId] = array_map('intval', $args);
        $event = Event::findOrFail($eventId);
        $units = app(\App\Services\Checkout\CheckoutSelection::class)->build($event, collect([['ticket_id' => $ticketId, 'qty' => 1]]))['units'];
        $order = app(\App\Services\Checkout\OrderPlacementService::class)->place(User::findOrFail($userId), $event, collect($units), $buyer,
            [['name' => 'Fan', 'email' => 'fan@example.test', 'phone' => '+201000000001', 'gender' => 'male', 'social_profile' => 'https://instagram.com/fan']], null, 'fake_card');

        return 'order='.$order->id;
    },
    // listing id, actor id
    'activate' => function () use ($args) {
        $r = app(\App\Services\Accommodation\StayCutover::class)->activate(Event::findOrFail((int) $args[0]), User::findOrFail((int) $args[1]));

        return 'retired='.implode(',', $r['retired']);
    },
];

// The first lock each operation takes, in the application's own lock order.
$preLock = [
    'stay-checkout' => fn () => Event::query()->whereKey((int) $args[0])->lockForUpdate()->first(),
    // Same order as the real settlement: listing row first, then the units.
    'settle' => function () use ($args) {
        $rows = \App\Models\StayReservation::where('order_id', (int) $args[0]);
        app(\App\Services\Accommodation\StayInventory::class)->lockListings((clone $rows)->pluck('event_id'));
        StayUnit::query()->whereIn('stay_unit_type_id', (clone $rows)->pluck('stay_unit_type_id'))
            ->where('is_active', true)->orderBy('id')->lockForUpdate()->get();
    },
    'legacy-checkout' => fn () => Event::query()->whereKey((int) $args[0])->lockForUpdate()->first(),
    'activate' => fn () => Event::query()->whereKey((int) Event::findOrFail((int) $args[0])->source_event_id)->lockForUpdate()->first(),
];

$started = microtime(true);
try {
    if ($role === 'first') {
        $detail = DB::transaction(function () use ($ops, $preLock, $op, $dir) {
            $preLock[$op]();
            touch($dir.'/locked');
            usleep(HOLD_MS * 1000);

            return $ops[$op]();
        });
    } else {
        $waitFor($dir.'/'.($role === 'go' ? 'go' : 'locked'));
        $started = microtime(true);
        $detail = $ops[$op]();
    }
    echo 'OK:'.$detail;
} catch (Illuminate\Validation\ValidationException $e) {
    echo 'FAIL:'.collect($e->errors())->flatten()->implode(' ');
} catch (Throwable $e) {
    echo 'FAIL:'.get_class($e).': '.$e->getMessage();
}
echo '|waited_ms='.(int) round((microtime(true) - $started) * 1000);
