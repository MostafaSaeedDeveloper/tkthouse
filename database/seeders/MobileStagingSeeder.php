<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Event;
use App\Models\EventFee;
use App\Models\EventLineup;
use App\Models\EventTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic data for an ISOLATED mobile staging/QA environment:
 *   php artisan db:seed --class=MobileStagingSeeder
 *
 * It refuses to run unless every guard passes, so it cannot touch production or a copy of production data:
 * - APP_ENV must be local, staging or testing (never production);
 * - mail must go to the log/array mailer (no real e-mails when tickets are issued);
 * - live payment gateways must be off;
 * - every existing user must be synthetic (@example.test), i.e. the database holds no real customers.
 * All people use @example.test addresses; payment methods are the built-in fake gateway only.
 */
class MobileStagingSeeder extends Seeder
{
    public const PASSWORD = 'StagingDemo123!';

    public function run(): void
    {
        self::assertSafeTarget();

        $events = [];
        foreach ([
            ['Midnight Frequencies (Staging)', 12, 'Synthetic Arena, New Cairo', [['Early Bird', 650, 'sold_out'], ['General Admission', 850, 'active'], ['VIP', 1800, 'active'], ['Couple Pass', 1500, 'active', true]]],
            ['Desert Sunrise Sessions (Staging)', 26, 'Test Dunes Camp, Sokhna', [['Day Pass', 1200, 'active'], ['Camping Pass', 2500, 'active']]],
            ['Neon Garden Live (Staging)', 40, 'Demo Gardens, Zamalek', [['Standing', 500, 'active'], ['Backstage', 2200, 'active']]],
        ] as [$name, $days, $location, $types]) {
            $event = Event::firstOrCreate(['name' => $name], [
                'event_date' => now()->addDays($days)->toDateString(), 'event_time' => '21:00:00', 'location' => $location,
                'description' => '<p>Synthetic staging event for mobile QA. No real performers, prices or venues.</p>',
                'house_rules' => "21+ only\nValid ID required at the door", 'status' => 'active', 'requires_booking_approval' => false,
            ]);
            foreach ($types as $i => $t) {
                EventTicket::firstOrCreate(['event_id' => $event->id, 'name' => $t[0]], [
                    'price' => $t[1], 'status' => $t[2], 'max_per_order' => 6, 'is_couple' => $t[3] ?? false, 'sort_order' => $i,
                ]);
            }
            foreach (['DJ Placeholder', 'Sample Collective'] as $i => $artist) {
                EventLineup::firstOrCreate(['event_id' => $event->id, 'artist_name' => $artist], ['performance_time' => sprintf('%02d:00', 22 + $i), 'sort_order' => $i]);
            }
            EventFee::firstOrCreate(['event_id' => $event->id, 'name' => 'Service fee'], ['fee_type' => 'percentage', 'value' => 5]);
            $events[] = $event;
        }

        PaymentMethod::updateOrCreate(['code' => 'fake_card'], ['name' => 'Card (test simulator)', 'provider' => 'fake', 'is_active' => true, 'is_default' => true, 'config' => []]);
        PaymentMethod::updateOrCreate(['code' => 'fake_wallet'], ['name' => 'Mobile wallet (test simulator)', 'provider' => 'fake', 'is_active' => true, 'config' => []]);
        PromoCode::updateOrCreate(['code' => 'STAGING10'], ['discount_type' => 'percent', 'discount_value' => 10, 'usage_limit' => 1000, 'used_count' => 0, 'is_active' => true]);

        $user = User::firstOrCreate(['email' => 'qa.customer@example.test'], [
            'name' => 'QA Customer', 'username' => 'qacustomer', 'phone' => '+201000000101',
            'password' => Hash::make(self::PASSWORD), 'email_verified_at' => now(), 'is_active' => true,
        ]);

        if (! Order::query()->where('user_id', $user->id)->exists()) {
            $customer = Customer::create(['first_name' => 'QA', 'last_name' => 'Customer', 'email' => $user->email, 'phone' => '+201000000101']);
            $order = Order::create([
                'customer_id' => $customer->id, 'user_id' => $user->id, 'order_number' => (string) random_int(1000000000, 9999999999),
                'status' => 'pending_payment', 'requires_approval' => false, 'payment_method' => 'fake_card', 'payment_link_token' => Str::random(40),
                'payment_timeout_started_at' => now(), 'payment_timeout_minutes' => 120, 'subtotal_amount' => 1700, 'total_amount' => 1785,
            ]);
            foreach (['QA Customer', 'QA Friend'] as $i => $holder) {
                OrderItem::create([
                    'order_id' => $order->id, 'event_id' => $events[0]->id, 'ticket_name' => 'General Admission', 'ticket_price' => 850, 'quantity' => 1,
                    'line_total' => 850, 'holder_name' => $holder, 'holder_email' => $i === 0 ? $user->email : 'qa.friend@example.test',
                    'holder_phone' => '+20100000010'.($i + 2), 'holder_gender' => $i === 0 ? 'female' : 'male', 'holder_social_profile' => '@qa.demo',
                ]);
            }
            // Paid through the normal model path, so the existing OrderObserver issues the tickets (mail → log).
            $order->forceFill(['status' => 'paid', 'paid_at' => now(), 'owner_unverified' => false])->save();
        }

        $this->command?->info('Mobile staging data ready. Sign in as qa.customer@example.test / '.self::PASSWORD.', promo STAGING10.');
    }

    public static function assertSafeTarget(): void
    {
        $env = app()->environment();
        if (app()->isProduction() || ! in_array($env, ['local', 'staging', 'testing'], true)) {
            throw new RuntimeException("MobileStagingSeeder refuses to run in the \"{$env}\" environment.");
        }
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new RuntimeException('MobileStagingSeeder refuses to run unless MAIL_MAILER is log or array (no real e-mails).');
        }
        if (config('payments.live_gateways.enabled')) {
            throw new RuntimeException('MobileStagingSeeder refuses to run while live payment gateways are enabled.');
        }
        if (User::query()->where('email', 'not like', '%@example.test')->exists()) {
            throw new RuntimeException('MobileStagingSeeder refuses to run: the database contains non-synthetic users (is this a copy of production?).');
        }
    }
}
