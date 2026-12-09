<?php
/**
 * TKT House STAGING preflight. Run on the staging server, in the unpacked release, AFTER .env is in place and
 * BEFORE migrations, seeders or switching traffic:
 *
 *   STAGING_EXPECTED_DB=<staging database name> php deploy/staging/preflight.php
 *
 * Read-only: boots the app's configuration, opens no database connection, writes nothing. Exits non-zero (and the
 * runbook says STOP) if anything looks like production or could reach real customers, gateways or messages.
 */

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$fail = [];
$ok = [];
$check = function (bool $pass, string $what) use (&$fail, &$ok) {
    $pass ? $ok[] = $what : $fail[] = $what;
};

$env = config('app.env');
$url = (string) config('app.url');
$host = strtolower((string) parse_url($url, PHP_URL_HOST));
$dbConn = config('database.default');
$db = (string) config("database.connections.$dbConn.database");
$expectedDb = (string) getenv('STAGING_EXPECTED_DB');

$check($env === 'staging', "APP_ENV is staging (is: $env)");
$check(config('app.debug') === false, 'APP_DEBUG is false');
$check(str_starts_with($url, 'https://'), "APP_URL is https ($url)");
$check($host !== '' && ! in_array($host, ['tkthouse.com', 'www.tkthouse.com'], true), "APP_URL is not the production site ($host)");
$check(config('app.key') !== null && config('app.key') !== '', 'APP_KEY is set (its own key, not production\'s)');
$check($expectedDb !== '' && $db === $expectedDb, "database is the expected staging DB (configured: $db, expected: ".($expectedDb ?: 'STAGING_EXPECTED_DB not set').')');
$check(! preg_match('/prod|live/i', $db), "database name does not look like production ($db)");
$check(in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER is log/array (no real e-mail)');
$check(! config('payments.live_gateways.enabled', false), 'live payment gateways are OFF');
$check((bool) config('payments.fake.enabled', false), 'fake payment gateway is ON');
$check(! config('payments.refunds.live_api_enabled', false), 'live refunds are OFF');
$check((bool) config('mobile.checkout.enabled', false), 'MOBILE_CHECKOUT_ENABLED is true (staging only)');
$check(str_contains(strtolower((string) config('cache.prefix')), 'staging'), 'CACHE_PREFIX contains "staging"');
$check(str_contains(strtolower((string) config('session.cookie')), 'staging'), 'SESSION_COOKIE contains "staging"');
$redisPrefix = (string) config('database.redis.options.prefix', '');
$check(config('cache.default') !== 'redis' && config('queue.default') !== 'redis' || str_contains(strtolower($redisPrefix), 'staging'), 'Redis (if used) has a staging prefix');
$check(config('notifications.whatsapp_enabled') === false, 'NOTIFY_WHATSAPP_ENABLED=false (no WhatsApp)');
$check(config('notifications.mail_allowlist') !== null, 'NOTIFY_MAIL_ALLOWLIST is set (e.g. none or @example.test)');
$check(config('notifications.phone_allowlist') !== null, 'NOTIFY_PHONE_ALLOWLIST is set (e.g. none)');

foreach ($ok as $line) {
    echo "  ok   $line\n";
}
foreach ($fail as $line) {
    echo "  FAIL $line\n";
}
if ($fail) {
    echo "\nSTOP: this does not look like an isolated staging environment. Do not migrate, seed or open traffic.\n";
    exit(1);
}
echo "\nPreflight passed: isolated staging configuration.\n";
