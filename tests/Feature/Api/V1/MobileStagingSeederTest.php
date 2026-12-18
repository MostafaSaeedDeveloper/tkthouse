<?php

namespace Tests\Feature\Api\V1;

use App\Models\IssuedTicket;
use App\Models\User;
use Database\Seeders\MobileStagingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class MobileStagingSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        config(['mail.default' => 'array', 'payments.live_gateways.enabled' => false]);
    }

    public function test_seeds_synthetic_data_usable_by_the_mobile_api(): void
    {
        $this->seed(MobileStagingSeeder::class);
        $this->seed(MobileStagingSeeder::class); // idempotent

        $this->assertSame(1, User::query()->where('email', 'qa.customer@example.test')->count());
        $this->assertSame(0, User::query()->where('email', 'not like', '%@example.test')->count());
        $this->assertGreaterThan(0, IssuedTicket::query()->count());

        $this->getJson('/api/v1/events')->assertOk()->assertJsonCount(3, 'data');
        $token = $this->postJson('/api/v1/auth/login', ['login' => 'qa.customer@example.test', 'password' => MobileStagingSeeder::PASSWORD, 'device_name' => 'test'])
            ->assertOk()->json('data.token');
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/me/tickets?when=upcoming')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_refuses_production_real_mail_live_gateways_and_real_users(): void
    {
        $refuses = function (callable $setup, string $needle) {
            $setup();
            try {
                MobileStagingSeeder::assertSafeTarget();
                $this->fail('Seeder guard did not refuse: '.$needle);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };

        $refuses(fn () => config(['mail.default' => 'smtp']), 'MAIL_MAILER');
        config(['mail.default' => 'array']);

        $refuses(fn () => config(['payments.live_gateways.enabled' => true]), 'live payment gateways');
        config(['payments.live_gateways.enabled' => false]);

        $refuses(fn () => User::factory()->create(['email' => 'someone@gmail.com']), 'non-synthetic users');
        User::query()->where('email', 'someone@gmail.com')->delete();

        $refuses(fn () => $this->app['env'] = 'production', 'production');
        $this->app['env'] = 'testing';
    }
}
