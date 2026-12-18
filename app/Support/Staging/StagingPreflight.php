<?php

namespace App\Support\Staging;

/**
 * Read-only checks that a configured app is an ISOLATED staging environment (deploy/staging/preflight.php runs them).
 * Opens no database or network connection and writes nothing. Every failed check is a reason to STOP the deployment.
 *
 * Inputs beyond the app's config, given as environment variables to the preflight command:
 *   STAGING_EXPECTED_DB      the staging database name the operator expects (required)
 *   STAGING_PAYMENT_MODE     "fake" (default: built-in fake gateway, no gateway keys at all) or "sandbox"
 *                            (official gateway sandbox: live-gateway code on, but only test/sandbox credentials)
 *   PRODUCTION_DB_HOST, PRODUCTION_DB_DATABASE, PRODUCTION_STORAGE_PATH, PRODUCTION_REDIS_HOST, PRODUCTION_FCM_PROJECT_ID
 *                            optional fingerprints of production; if given, staging must not match them
 */
class StagingPreflight
{
    private const PRODUCTION_HOSTS = ['tkthouse.com', 'www.tkthouse.com', 'api.tkthouse.com'];

    /** @var list<array{0: bool, 1: string}> */
    private array $results = [];

    /** @param array<string, string|null> $env */
    public function __construct(private readonly array $env)
    {
    }

    public static function fromProcessEnv(): self
    {
        $keys = ['STAGING_EXPECTED_DB', 'STAGING_PAYMENT_MODE', 'PRODUCTION_DB_HOST', 'PRODUCTION_DB_DATABASE',
            'PRODUCTION_STORAGE_PATH', 'PRODUCTION_REDIS_HOST', 'PRODUCTION_FCM_PROJECT_ID'];

        return new self(array_combine($keys, array_map(fn ($k) => getenv($k) === false ? null : (string) getenv($k), $keys)));
    }

    /** @return array{ok: list<string>, fail: list<string>} */
    public function run(): array
    {
        $this->results = [];
        $this->app();
        $this->database();
        $this->namespaces();
        $this->storage();
        $this->messages();
        $this->payments();

        return [
            'ok' => array_values(array_map(fn ($r) => $r[1], array_filter($this->results, fn ($r) => $r[0]))),
            'fail' => array_values(array_map(fn ($r) => $r[1], array_filter($this->results, fn ($r) => ! $r[0]))),
        ];
    }

    private function check(bool $pass, string $what): void
    {
        $this->results[] = [$pass, $what];
    }

    private function env(string $key): string
    {
        return trim((string) ($this->env[$key] ?? ''));
    }

    public static function isProductionHost(string $host): bool
    {
        $host = strtolower(trim($host, '. '));

        return in_array($host, self::PRODUCTION_HOSTS, true)
            || (str_ends_with($host, '.tkthouse.com') && ! str_contains($host, 'staging'));
    }

    private function app(): void
    {
        $env = (string) config('app.env');
        $url = (string) config('app.url');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        $this->check($env === 'staging', "APP_ENV is staging (is: {$env})");
        $this->check(config('app.debug') === false, 'APP_DEBUG is false');
        $this->check(str_starts_with($url, 'https://'), "APP_URL uses HTTPS ({$url})");
        $this->check($host !== '' && ! self::isProductionHost($host), "APP_URL is not a production domain ({$host})");
        $this->check((string) config('app.key') !== '', 'APP_KEY is set (a new key, never production\'s)');
        $sessionDomain = (string) config('session.domain');
        $this->check($sessionDomain === '' || ! self::isProductionHost($sessionDomain), "SESSION_DOMAIN is not production ({$sessionDomain})");
    }

    private function database(): void
    {
        $conn = (string) config('database.default');
        $db = (string) config("database.connections.{$conn}.database");
        $dbHost = strtolower((string) config("database.connections.{$conn}.host"));
        $expected = $this->env('STAGING_EXPECTED_DB');

        $this->check($expected !== '' && $db === $expected, "database is the expected staging DB (configured: {$db}, expected: ".($expected ?: 'STAGING_EXPECTED_DB not set').')');
        $this->check(str_contains(strtolower($db), 'staging'), "database name contains \"staging\" ({$db})");
        $this->check(! preg_match('/prod|live/i', $db), "database name does not look like production ({$db})");
        $prodDb = $this->env('PRODUCTION_DB_DATABASE');
        $prodHost = strtolower($this->env('PRODUCTION_DB_HOST'));
        $this->check(! ($prodDb !== '' && $db === $prodDb && ($prodHost === '' || $dbHost === $prodHost)), 'database is not the production database');
        $this->check($prodHost === '' || $dbHost !== $prodHost, "database host is not the production host ({$dbHost})");
    }

    private function namespaces(): void
    {
        $staging = fn (?string $v) => str_contains(strtolower((string) $v), 'staging');
        $redisUsed = in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver')], true);
        $redisPrefix = (string) config('database.redis.options.prefix', '');
        $redisHost = strtolower((string) config('database.redis.default.host'));
        $prodRedis = strtolower($this->env('PRODUCTION_REDIS_HOST'));

        $this->check($staging(config('cache.prefix')), 'CACHE_PREFIX contains "staging"');
        $this->check($staging(config('session.cookie')), 'SESSION_COOKIE contains "staging"');
        $this->check(! $redisUsed || $staging($redisPrefix), 'Redis prefix contains "staging" (if Redis is used)');
        $this->check(! $redisUsed || $prodRedis === '' || $redisHost !== $prodRedis, 'Redis is not the production Redis server');

        $queue = (string) config('queue.default');
        $queueName = (string) config("queue.connections.{$queue}.queue");
        $this->check(match ($queue) {
            'database', 'sync', 'null' => true,                      // the staging database checked above
            'redis' => $staging($redisPrefix),
            default => $staging($queueName),                          // sqs, beanstalkd...: the queue name must be staging's
        }, "queue is staging-only ({$queue}".($queueName !== '' ? ":{$queueName}" : '').')');
    }

    private function storage(): void
    {
        $staging = fn (?string $v) => str_contains(strtolower((string) $v), 'staging');
        $prodPath = rtrim($this->env('PRODUCTION_STORAGE_PATH'), '/');
        $storage = realpath(storage_path()) ?: storage_path();

        foreach (array_unique([(string) config('filesystems.default'), 'public']) as $disk) {
            $driver = (string) config("filesystems.disks.{$disk}.driver");
            if ($driver === 's3') {
                $this->check($staging(config("filesystems.disks.{$disk}.bucket")), "disk {$disk}: bucket name contains \"staging\"");
            } elseif ($driver === 'local') {
                $root = (string) config("filesystems.disks.{$disk}.root");
                $real = realpath($root) ?: $root;
                $this->check($prodPath === '' || ! str_starts_with($real, $prodPath), "disk {$disk}: not inside production storage ({$real})");
            } else {
                $this->check(false, "disk {$disk}: unknown driver {$driver}, check it is staging-only");
            }
        }
        $this->check($prodPath === '' || ! str_starts_with($storage, $prodPath), "storage/ is not production's ({$storage})");
    }

    private function messages(): void
    {
        $mailer = (string) config('mail.default');
        $this->check(in_array($mailer, ['log', 'array'], true), "MAIL_MAILER is log/array, no real e-mail (is: {$mailer})");
        $this->check(config('notifications.mail_allowlist') !== null, 'NOTIFY_MAIL_ALLOWLIST is set (e.g. none or @example.test)');
        $this->check(config('notifications.whatsapp_enabled') === false, 'NOTIFY_WHATSAPP_ENABLED=false (no WhatsApp)');
        $this->check(config('notifications.phone_allowlist') !== null, 'NOTIFY_PHONE_ALLOWLIST is set (e.g. none)');

        $allowed = trim((string) config('push.allowed_emails'));
        $this->check(! config('push.enabled') || ($allowed !== '*' && $allowed !== ''), 'push is off, or limited to an allowlist (never "*")');
        $prodFcm = $this->env('PRODUCTION_FCM_PROJECT_ID');
        $this->check($prodFcm === '' || (string) config('push.fcm.project_id') !== $prodFcm, 'FCM project is not production\'s');
    }

    private function payments(): void
    {
        $mode = $this->env('STAGING_PAYMENT_MODE') ?: 'fake';
        $this->check(in_array($mode, ['fake', 'sandbox'], true), "STAGING_PAYMENT_MODE is fake or sandbox (is: {$mode})");
        $this->check(! config('payments.refunds.live_api_enabled', false), 'live refund API is OFF');

        $paymob = array_filter([
            config('services.paymob.api_key'), config('services.paymob.secret_key'), config('services.paymob.public_key'), config('payments.paymob.hmac_secret'),
        ], fn ($v) => (string) $v !== '');
        $fawaterak = (string) config('services.fawaterak.api_key');

        if ($mode === 'fake') {
            $this->check((bool) config('payments.fake.enabled', false), 'fake payment gateway is ON');
            $this->check(! config('payments.live_gateways.enabled', false), 'live gateway code is OFF');
            $this->check($paymob === [], 'no Paymob credentials present');
            $this->check($fawaterak === '', 'no Fawaterak credentials present');

            return;
        }

        // Sandbox: only credentials that identify themselves as test/sandbox, and the Fawaterak staging API.
        $secret = (string) config('services.paymob.secret_key');
        $public = (string) config('services.paymob.public_key');
        $this->check($secret === '' || str_starts_with($secret, 'egy_sk_test_'), 'Paymob secret key is a TEST key (egy_sk_test_…)');
        $this->check($public === '' || str_starts_with($public, 'egy_pk_test_'), 'Paymob public key is a TEST key (egy_pk_test_…)');
        $this->check((bool) config('payments.paymob.require_hmac'), 'PAYMOB_REQUIRE_HMAC=true (callbacks are verified on staging as in production)');
        $fawUrl = strtolower((string) config('services.fawaterak.api_url'));
        $this->check($fawaterak === '' || str_contains((string) parse_url($fawUrl, PHP_URL_HOST), 'staging'), "Fawaterak points at its staging API ({$fawUrl})");
    }
}
