<?php
/**
 * TKT House STAGING preflight. Run on the staging server, in the unpacked release, AFTER .env is in place and
 * BEFORE migrations, seeders or switching traffic:
 *
 *   STAGING_EXPECTED_DB=<staging database name> [STAGING_PAYMENT_MODE=fake|sandbox] \
 *   [PRODUCTION_DB_HOST=… PRODUCTION_DB_DATABASE=… PRODUCTION_STORAGE_PATH=… PRODUCTION_REDIS_HOST=… PRODUCTION_FCM_PROJECT_ID=…] \
 *   php deploy/staging/preflight.php
 *
 * Read-only: boots the app's configuration, opens no database or network connection, writes nothing. Exits non-zero
 * (and the runbook says STOP) if anything looks like production or could reach real customers, gateways or messages.
 * The checks live in App\Support\Staging\StagingPreflight and are unit-tested (tests/Unit/StagingPreflightTest.php).
 */

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$result = App\Support\Staging\StagingPreflight::fromProcessEnv()->run();

foreach ($result['ok'] as $line) {
    echo "  ok   $line\n";
}
foreach ($result['fail'] as $line) {
    echo "  FAIL $line\n";
}
if ($result['fail']) {
    echo "\nSTOP: this does not look like an isolated staging environment. Do not migrate, seed or open traffic.\n";
    exit(1);
}
echo "\nPreflight passed: isolated staging configuration.\n";
