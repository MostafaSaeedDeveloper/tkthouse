<?php

namespace Tests\Feature;

use App\Support\Staging\StagingPreflight;
use Tests\TestCase;

/** B2: the staging preflight refuses every configuration that could touch production, real money or real people. */
class StagingPreflightTest extends TestCase
{
    private array $env = ['STAGING_EXPECTED_DB' => 'tkthouse_staging'];

    protected function setUp(): void
    {
        parent::setUp();
        // A correct, isolated staging configuration (what .env.staging.example produces).
        config([
            'app.env' => 'staging', 'app.debug' => false, 'app.url' => 'https://staging-api.example.test', 'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.domain' => 'staging-api.example.test', 'session.cookie' => 'tkthouse_staging_session', 'session.driver' => 'database',
            'database.default' => 'mysql', 'database.connections.mysql.database' => 'tkthouse_staging', 'database.connections.mysql.host' => 'staging-db.internal',
            'cache.default' => 'database', 'cache.prefix' => 'tkthouse-staging-', 'queue.default' => 'database',
            'database.redis.options.prefix' => 'tkthouse-staging-',
            'filesystems.default' => 'local',
            'mail.default' => 'log', 'notifications.mail_allowlist' => [], 'notifications.whatsapp_enabled' => false, 'notifications.phone_allowlist' => [],
            'push.enabled' => false, 'push.allowed_emails' => 'none',
            'payments.fake.enabled' => true, 'payments.live_gateways.enabled' => false, 'payments.refunds.live_api_enabled' => false,
            'services.paymob.api_key' => null, 'services.paymob.secret_key' => null, 'services.paymob.public_key' => null, 'payments.paymob.hmac_secret' => null,
            'services.fawaterak.api_key' => null, 'services.fawaterak.api_url' => 'https://app.fawaterk.com/api/v2',
        ]);
    }

    private function fails(array $env = []): array
    {
        return (new StagingPreflight($env + $this->env))->run()['fail'];
    }

    private function assertRefused(string $needle, array $config = [], array $env = []): void
    {
        config($config);
        $fails = $this->fails($env);
        $this->assertNotEmpty(array_filter($fails, fn ($f) => str_contains($f, $needle)), "expected a failure containing \"{$needle}\", got: ".implode(' | ', $fails));
    }

    public function test_a_correct_isolated_staging_configuration_passes(): void
    {
        $this->assertSame([], $this->fails());
    }

    public function test_refuses_production_app_env_debug_and_plain_http(): void
    {
        $this->assertRefused('APP_ENV is staging', ['app.env' => 'production']);
        $this->assertRefused('APP_DEBUG', ['app.debug' => true]);
        $this->assertRefused('HTTPS', ['app.url' => 'http://staging-api.example.test']);
    }

    public function test_refuses_production_domains(): void
    {
        foreach (['https://tkthouse.com', 'https://www.tkthouse.com', 'https://api.tkthouse.com', 'https://app.tkthouse.com'] as $url) {
            $this->assertRefused('not a production domain', ['app.url' => $url]);
        }
        $this->assertRefused('SESSION_DOMAIN', ['session.domain' => '.tkthouse.com']);
        $this->assertFalse(StagingPreflight::isProductionHost('staging.tkthouse.com'));
    }

    public function test_refuses_the_production_database(): void
    {
        $this->assertRefused('expected staging DB', [], ['STAGING_EXPECTED_DB' => '']);
        $this->assertRefused('contains "staging"', ['database.connections.mysql.database' => 'tkthouse'], ['STAGING_EXPECTED_DB' => 'tkthouse']);
        $this->assertRefused('not look like production', ['database.connections.mysql.database' => 'tkthouse_staging_prod_copy'], ['STAGING_EXPECTED_DB' => 'tkthouse_staging_prod_copy']);
        $this->assertRefused('not the production database', ['database.connections.mysql.database' => 'tkthouse_staging'], ['PRODUCTION_DB_DATABASE' => 'tkthouse_staging', 'PRODUCTION_DB_HOST' => 'staging-db.internal']);
        $this->assertRefused('not the production host', [], ['PRODUCTION_DB_HOST' => 'staging-db.internal']);
    }

    public function test_refuses_shared_cache_session_queue_and_redis_namespaces(): void
    {
        $this->assertRefused('CACHE_PREFIX', ['cache.prefix' => 'laravel_cache_']);
        $this->assertRefused('SESSION_COOKIE', ['session.cookie' => 'tkthouse_session']);
        $this->assertRefused('Redis prefix', ['cache.default' => 'redis', 'database.redis.options.prefix' => 'tkthouse_']);
        $this->assertRefused('queue is staging-only', ['queue.default' => 'redis', 'database.redis.options.prefix' => 'tkthouse_']);
        $this->assertRefused('queue is staging-only', ['queue.default' => 'sqs', 'queue.connections.sqs.queue' => 'tkthouse-jobs']);
        $this->assertRefused('not the production Redis', ['session.driver' => 'redis', 'database.redis.default.host' => 'redis.prod'], ['PRODUCTION_REDIS_HOST' => 'redis.prod']);
    }

    public function test_refuses_shared_storage(): void
    {
        $this->assertRefused('bucket name contains', ['filesystems.default' => 's3', 'filesystems.disks.s3.bucket' => 'tkthouse-media']);
        $this->assertRefused('not inside production storage', [], ['PRODUCTION_STORAGE_PATH' => realpath(storage_path())]);
    }

    public function test_refuses_real_mail_whatsapp_and_unrestricted_push(): void
    {
        $this->assertRefused('MAIL_MAILER', ['mail.default' => 'smtp']);
        $this->assertRefused('WhatsApp', ['notifications.whatsapp_enabled' => true]);
        $this->assertRefused('NOTIFY_MAIL_ALLOWLIST', ['notifications.mail_allowlist' => null]);
        $this->assertRefused('push is off', ['push.enabled' => true, 'push.allowed_emails' => '*']);
        $this->assertRefused('FCM project', ['push.fcm.project_id' => 'tkthouse-prod'], ['PRODUCTION_FCM_PROJECT_ID' => 'tkthouse-prod']);
    }

    public function test_refuses_real_payment_credentials(): void
    {
        $this->assertRefused('no Paymob credentials', ['services.paymob.secret_key' => 'egy_sk_live_abc']);
        $this->assertRefused('no Fawaterak credentials', ['services.fawaterak.api_key' => 'abc']);
        $this->assertRefused('live gateway code is OFF', ['payments.live_gateways.enabled' => true]);
        $this->assertRefused('live refund API', ['payments.refunds.live_api_enabled' => true]);
        $this->assertRefused('fake or sandbox', [], ['STAGING_PAYMENT_MODE' => 'live']);

        // Sandbox mode accepts only self-identifying test credentials and the Fawaterak staging API.
        $sandbox = ['STAGING_PAYMENT_MODE' => 'sandbox'];
        $this->assertRefused('PAYMOB_REQUIRE_HMAC', [], $sandbox);
        $this->assertRefused('TEST key', ['services.paymob.secret_key' => 'egy_sk_live_abc'], $sandbox);
        $this->assertRefused('Fawaterak points at its staging API', ['services.fawaterak.api_key' => 'k'], $sandbox);
        config(['services.paymob.secret_key' => 'egy_sk_test_abc', 'services.paymob.public_key' => 'egy_pk_test_abc',
            'services.fawaterak.api_key' => 'k', 'services.fawaterak.api_url' => 'https://staging.fawaterk.com/api/v2', 'payments.live_gateways.enabled' => true, 'payments.refunds.live_api_enabled' => false, 'payments.paymob.require_hmac' => true]);
        $this->assertSame([], $this->fails($sandbox));
    }

    public function test_the_script_exits_non_zero_on_this_test_environment(): void
    {
        exec('cd '.escapeshellarg(base_path()).' && STAGING_EXPECTED_DB=x php deploy/staging/preflight.php 2>&1', $out, $code);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('STOP', implode("\n", $out));
    }
}
