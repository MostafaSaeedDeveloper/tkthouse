<?php

namespace Tests\Feature\Api\V1;

use App\Http\Controllers\CheckoutController as WebsiteCheckoutController;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\Mobile\Checkout\MobileCheckoutRules;
use App\Services\Mobile\Checkout\PaymentStatePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsOrders;
use Tests\TestCase;

/**
 * The app mirrors three private pieces of the website checkout controller instead of refactoring live code. These tests
 * run the website's own private methods (via reflection) and the mobile copies on the same inputs: any drift fails here.
 */
class CheckoutParityTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function website(): WebsiteCheckoutController
    {
        return app(WebsiteCheckoutController::class);
    }

    private function callPrivate(object $target, string $method, array $args): mixed
    {
        $m = new \ReflectionMethod($target, $method);
        $m->setAccessible(true);

        return $m->invokeArgs($target, $args);
    }

    private function outcome(callable $fn): array
    {
        try {
            return ['ok' => $fn()];
        } catch (ValidationException $e) {
            return ['errors' => $e->errors()];
        }
    }

    public function test_name_and_phone_patterns_are_identical(): void
    {
        $ref = new \ReflectionClass(WebsiteCheckoutController::class);
        $this->assertSame($ref->getConstant('NAME_PATTERN'), MobileCheckoutRules::NAME_PATTERN);
        $this->assertSame($ref->getConstant('PHONE_PATTERN'), MobileCheckoutRules::PHONE_PATTERN);
    }

    public function test_attendee_validation_matches_the_website_on_the_same_inputs(): void
    {
        config(['checkout.blocked_email_domains' => ['example.com']]);
        $good = ['name' => 'Salma Ali', 'email' => 'salma@mail.test', 'phone' => '+20 (100) 123-4567', 'gender' => 'female', 'social_profile' => '@salma'];

        $cases = [
            [[$good], 1, []],
            [[$good, $good], 1, []],                                                  // wrong count
            [[array_merge($good, ['name' => 'Ahmed 2'])], 1, []],                     // digits
            [[array_merge($good, ['name' => 'محمد عبد الله'])], 1, []],               // Arabic is a valid name
            [[array_merge($good, ['name' => '<b>x</b>'])], 1, []],                    // markup
            [[array_merge($good, ['phone' => 'abc'])], 1, []],
            [[array_merge($good, ['email' => 'x@example.com'])], 1, []],              // blocked domain
            [[array_merge($good, ['email' => 'x@sub.example.com'])], 1, []],
            [[array_merge($good, ['gender' => ''])], 1, []],
            [[array_merge($good, ['gender' => ''])], 1, ['male']],                    // fixed gender decides
            [[array_merge($good, ['gender' => 'female'])], 1, ['male']],
            [[array_merge($good, ['social_profile' => '  '])], 1, []],
            [[[]], 1, []],
            [[$good, array_merge($good, ['name' => '', 'email' => ''])], 2, [null, 'female']],
        ];

        foreach ($cases as $i => [$attendees, $count, $genders]) {
            $web = $this->outcome(fn () => $this->callPrivate($this->website(), 'validateAttendees', [$attendees, $count, $genders]));
            $app = $this->outcome(fn () => app(MobileCheckoutRules::class)->attendees($attendees, $count, $genders));
            $this->assertEquals($web, $app, "attendee case {$i}");
        }
    }

    public function test_buyer_validation_matches_the_website_for_guests(): void
    {
        config(['checkout.blocked_email_domains' => ['example.com']]);
        $cases = [
            ['full_name' => 'Omar Khaled', 'email' => 'omar@mail.test', 'phone' => '+201001234567'],
            ['full_name' => 'Omar', 'email' => 'omar@mail.test', 'phone' => ''],                 // single name → last name "-"
            ['full_name' => 'Omar  El  Sayed', 'email' => ' omar@mail.test ', 'phone' => null],
            ['full_name' => 'Omar 7', 'email' => 'omar@mail.test'],
            ['full_name' => 'Omar Khaled', 'email' => 'omar@example.com'],
            ['full_name' => 'Omar Khaled', 'email' => 'not-email'],
            ['full_name' => 'Omar Khaled', 'email' => 'omar@mail.test', 'phone' => 'phone'],
            ['full_name' => '', 'email' => ''],
        ];

        foreach ($cases as $i => $input) {
            // As the HTTP kernel delivers it to both controllers (TrimStrings + ConvertEmptyStringsToNull).
            $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
            $request = \Illuminate\Http\Request::create('/checkout', 'POST', $input);
            $request->setLaravelSession(app('session.store'));
            $web = $this->outcome(fn () => $this->callPrivate($this->website(), 'validateBuyer', [$request]));
            $app = $this->outcome(fn () => app(MobileCheckoutRules::class)->buyer($input, null));

            if (isset($web['errors'])) {
                $this->assertArrayHasKey('errors', $app, "buyer case {$i}");
                // The app shows name errors on its single full_name field.
                $webFields = collect(array_keys($web['errors']))->map(fn ($f) => in_array($f, ['first_name', 'last_name'], true) ? 'full_name' : $f)->unique()->sort()->values()->all();
                $this->assertSame($webFields, collect(array_keys($app['errors']))->sort()->values()->all(), "buyer case {$i}");
                $this->assertSame(collect($web['errors'])->flatten()->unique()->sort()->values()->all(), collect($app['errors'])->flatten()->unique()->sort()->values()->all(), "buyer case {$i} messages");
            } else {
                $this->assertEquals($web, $app, "buyer case {$i}");
            }
        }
    }

    public function test_payment_state_matches_the_website_confirmation_state(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        $this->makeMethod('fake', 'fake_card');
        $presenter = app(PaymentStatePresenter::class);

        $attempt = fn (Order $o, string $status) => PaymentAttempt::create(['order_id' => $o->id, 'provider' => 'fake', 'method_code' => 'fake_card', 'reference' => $o->order_number.'-'.uniqid(), 'amount' => 100, 'status' => $status]);

        $orders = [];
        $orders['unpaid'] = $this->makePendingOrder($user);
        $orders['pending'] = $this->makePendingOrder($user);
        $attempt($orders['pending'], 'initiated');
        $orders['failed'] = $this->makePendingOrder($user);
        $attempt($orders['failed'], 'failed');
        $orders['failed_then_open'] = $this->makePendingOrder($user);
        $attempt($orders['failed_then_open'], 'failed');
        $attempt($orders['failed_then_open'], 'initiated');
        foreach (['paid', 'pending_approval', 'canceled', 'rejected', 'refunded', 'on_hold'] as $status) {
            $o = $this->makePendingOrder($user);
            Order::query()->whereKey($o->id)->update(['status' => $status]);
            $orders[$status] = $o->fresh();
        }

        foreach ($orders as $label => $order) {
            $web = $this->callPrivate($this->website(), 'confirmationState', [$order->fresh()]);
            $this->assertSame($web, $presenter->state($order->fresh()), "state for {$label}");
        }
    }
}
