<?php

namespace App\Console\Commands;

use App\Models\AccommodationPeriod;
use App\Models\AccommodationRate;
use App\Models\Customer;
use App\Models\Event;
use App\Models\EventFee;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\User;
use App\Services\Checkout\CheckoutSelection;
use App\Services\Checkout\OrderPlacementService;
use App\Services\TicketIssuanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * LOCAL PREVIEW ONLY. Builds a synthetic copy of After Hours (#38) in an empty local database, runs the real
 * AfterHoursAccommodationSeeder on it, then fills in DEMO times, unit counts and prices and a few demo orders so every screen
 * can be previewed. All values are invented for the demo and are unrelated to the real event's configuration.
 */
class AccommodationDemo extends Command
{
    protected $signature = 'accommodation:demo {--force-local : Required confirmation that this is a local database}';

    protected $description = 'LOCAL ONLY: create a synthetic After Hours replica with demo accommodation data for previewing';

    public function handle(): int
    {
        if (app()->isProduction() || ! app()->environment(['local', 'testing']) || ! $this->option('force-local')) {
            $this->error('Refused: this demo helper runs only with APP_ENV=local (or testing) and --force-local. It never runs in production.');

            return self::FAILURE;
        }
        if (Event::query()->whereKey(38)->exists()) {
            $this->error('Event #38 already exists in this database; the demo only builds into an empty local database.');

            return self::FAILURE;
        }
        Mail::fake();
        config(['notifications.whatsapp.enabled' => false]);

        DB::transaction(function () {
            $event = new Event();
            $event->forceFill([
                'id' => 38, 'name' => 'After Hours', 'slug' => 'after-hours', 'event_date' => '2026-12-31', 'end_date' => '2027-01-02', 'event_time' => '14:00:00',
                'location' => 'Forgotten Island', 'status' => 'active', 'requires_booking_approval' => false,
                'description' => '<p>Three days on a forgotten island: open-air stages from sunset to sunrise, a beach, and a place to stay right by the music.</p>',
                'house_rules' => "Bring a valid ID.\nAccommodation check-in from the times shown on your booking.",
            ])->save();
            EventFee::create(['event_id' => 38, 'name' => 'Service fee', 'fee_type' => 'percentage', 'value' => 5]);

            $rows = [
                2725 => ['Day 01 — 31 Dec', 900], 2726 => ['Day 02 — 1 Jan', 900], 2727 => ['Day 01 + Day 02 Pass', 1500],
                2728 => ['Accommodation — Hut (2–3 pax)', 2000], 2729 => ['Accommodation — Tent (2 pax)', 1500], 2730 => ['Accommodation — Tent (3–4 pax)', 2500],
                2731 => ['Couple — Day 01 (31 Dec)', 1700], 2732 => ['Couple — Day 02 (1 Jan)', 1700], 2733 => ['Couple — 2 Days Access', 2800],
            ];
            $i = 0;
            foreach ($rows as $id => [$name, $price]) {
                $t = new EventTicket();
                $t->forceFill(['id' => $id, 'event_id' => 38, 'name' => $name, 'price' => $price, 'status' => 'active', 'max_per_order' => str_starts_with($name, 'Couple') ? 2 : 10,
                    'is_couple' => str_starts_with($name, 'Couple'), 'color' => str_starts_with($name, 'Accommodation') ? '#FFD200' : '#111111', 'sort_order' => $i++])->save();
            }

            // A historical admission sale with an issued ticket, made before accommodation existed (to show it is preserved).
            $this->sale(38, 2725, 'Day 01 — 31 Dec', 900, 'Ahmed Fathy', null);
        });

        $this->info('Synthetic After Hours (#38) created. Running the real seeder on it…');
        Artisan::call('db:seed', ['--class' => 'AfterHoursAccommodationSeeder', '--force' => true], $this->output);

        // DEMO configuration (invented values for previewing only).
        $times = ['Night 1' => ['2026-12-31 14:00', '2027-01-01 12:00'], 'Night 2' => ['2027-01-01 14:00', '2027-01-02 12:00'], 'Full Stay' => ['2026-12-31 14:00', '2027-01-02 12:00']];
        foreach (AccommodationPeriod::query()->where('event_id', 38)->get() as $p) {
            $p->update(['check_in_at' => Carbon::parse($times[$p->name][0]), 'check_out_at' => Carbon::parse($times[$p->name][1]), 'needs_confirmation' => false]);
        }
        $config = [2728 => [20, [2000, 2000, 3500]], 2729 => [30, [1500, 1500, 2500]], 2730 => [15, [2500, 2500, 4000]]];
        $periods = AccommodationPeriod::query()->where('event_id', 38)->orderBy('sort_order')->get()->values();
        foreach ($config as $ticketId => [$units, $prices]) {
            EventTicket::query()->whereKey($ticketId)->update(['accommodation_inventory' => $units, 'description' => $ticketId === 2728 ? 'Wooden hut steps from the beach stage' : null]);
            foreach ($periods as $i => $p) {
                AccommodationRate::query()->where('event_ticket_id', $ticketId)->where('accommodation_period_id', $p->id)->update(['price' => $prices[$i], 'is_enabled' => true]);
            }
        }
        Event::query()->whereKey(38)->update(['accommodation_selector_enabled' => true]);

        // Demo orders through the real checkout services: admission, accommodation, mixed; and the large tent fully booked for Night 1.
        $user = User::query()->where('email', 'demo.buyer@example.test')->first() ?? tap((new User())->forceFill(['name' => 'Demo Buyer', 'username' => 'demo-buyer', 'email' => 'demo.buyer@example.test', 'password' => bcrypt(str()->random(24)), 'email_verified_at' => now()]))->save();
        [$n1, $n2, $full] = [$periods[0]->id, $periods[1]->id, $periods[2]->id];
        $this->order($user, 'Ahmed', [['ticket_id' => 2727, 'qty' => 2]]);
        $this->order($user, 'Sara', [['ticket_id' => 2728, 'qty' => 1, 'period_id' => $full]]);
        $this->order($user, 'Omar', [['ticket_id' => 2725, 'qty' => 2], ['ticket_id' => 2729, 'qty' => 1, 'period_id' => $n1]]);
        $this->order($user, 'Laila', [['ticket_id' => 2730, 'qty' => 10, 'period_id' => $n1]]);
        $this->order($user, 'Karim', [['ticket_id' => 2730, 'qty' => 5, 'period_id' => $n1]]);
        $this->order($user, 'Mona', [['ticket_id' => 2728, 'qty' => 3, 'period_id' => $n2]], 'pending_payment');

        $this->info('Demo ready: /events/after-hours (public) and Admin → Events → After Hours. Demo values are synthetic.');

        return self::SUCCESS;
    }

    private function order(User $user, string $first, array $rows, string $status = 'paid'): void
    {
        $event = Event::query()->findOrFail(38);
        $units = collect(app(CheckoutSelection::class)->build($event, collect($rows))['units']);
        $attendees = $units->map(fn ($u) => ['name' => $first.' Hassan', 'email' => strtolower($first).'@example.test', 'phone' => '01000000000', 'gender' => $u['category'] === 'accommodation' ? '' : 'male', 'social_profile' => $u['category'] === 'accommodation' ? '' : 'https://instagram.com/'.strtolower($first)])->all();
        $order = app(OrderPlacementService::class)->place($user, $event, $units, ['first_name' => $first, 'last_name' => 'Hassan', 'email' => strtolower($first).'@example.test', 'phone' => '01000000000'], $attendees, null, 'fake_card');
        if ($status === 'paid') {
            $order->forceFill(['status' => 'paid', 'paid_at' => now()])->saveQuietly();
            app(TicketIssuanceService::class)->issueIfPaid($order->fresh());
        }
    }

    private function sale(int $eventId, int $ticketId, string $ticketName, float $price, string $holder, ?string $category): void
    {
        $customer = Customer::create(['first_name' => 'Ahmed', 'last_name' => 'Fathy', 'email' => 'ahmed.history@example.test', 'phone' => '01000000001']);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => '2612010001', 'status' => 'paid', 'paid_at' => now()->subDays(20), 'payment_method' => 'fake_card', 'subtotal_amount' => $price, 'total_amount' => $price]);
        $order->items()->create(['event_id' => $eventId, 'event_ticket_id' => $ticketId, 'ticket_name' => 'After Hours - '.$ticketName, 'ticket_price' => $price, 'quantity' => 1, 'line_total' => $price, 'holder_name' => $holder, 'holder_email' => 'ahmed.history@example.test', 'holder_phone' => '01000000001', 'holder_gender' => 'male', 'ticket_category' => $category]);
        app(TicketIssuanceService::class)->issueIfPaid($order->fresh());
    }
}
