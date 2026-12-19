<?php

namespace Tests\Feature\Accommodation;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\DisposableRaceDatabase;
use Tests\TestCase;

/**
 * Issue 4 (final checks): the destructive race tests refuse BEFORE any reset unless the database is provably disposable.
 * Every refusal here uses synthetic configuration and a STUBBED reset/probe; no test aims at a real database.
 */
class RaceDatabaseGuardTest extends TestCase
{
    /** A configuration that passes every check (synthetic). */
    private function good(array $override = [], array $connection = []): array
    {
        return array_merge([
            'opt_in' => '1', 'allowed_socket' => null, 'env_db_url' => null, 'app_env' => 'testing', 'config_cached' => false, 'default' => 'mysql',
            'connection' => array_merge(['driver' => 'mysql', 'url' => null, 'host' => '127.0.0.1', 'port' => '3317', 'database' => 'tkt_stay_race',
                'username' => 'race', 'unix_socket' => ''], $connection),
            'cache' => 'array',
        ], $override);
    }

    private function goodServer(array $override = []): array
    {
        return array_merge(['database' => 'tkt_stay_race', 'current_user' => 'race@127.0.0.1', 'transport' => '127.0.0.1 via TCP/IP',
            'grants' => ['GRANT USAGE ON *.* TO `race`@`127.0.0.1`', 'GRANT ALL PRIVILEGES ON `tkt_stay_race`.* TO `race`@`127.0.0.1`']], $override);
    }

    /** @return array{0: ?string, 1: int, 2: int} [refusal message, reset calls, probe calls] */
    private function attempt(array $facts, array|\Closure|null $server = null): array
    {
        $resets = 0;
        $probes = 0;
        $probe = function () use (&$probes, $server) {
            $probes++;

            return $server instanceof \Closure ? $server() : ($server ?? $this->goodServer());
        };
        try {
            DisposableRaceDatabase::resetIfSafe($facts, $probe, function () use (&$resets) {
                $resets++;
            });

            return [null, $resets, $probes];
        } catch (RuntimeException $e) {
            return [$e->getMessage(), $resets, $probes];
        }
    }

    public function test_a_disposable_local_database_with_a_restricted_account_is_reset_exactly_once(): void
    {
        [$refused, $resets, $probes] = $this->attempt($this->good());
        $this->assertNull($refused);
        $this->assertSame([1, 1], [$resets, $probes]);
    }

    public static function staticMismatches(): array
    {
        return [
            'no opt-in' => [['opt_in' => false], [], 'not opted in'],
            'production' => [['app_env' => 'production'], [], 'APP_ENV is "production"'],
            'local env' => [['app_env' => 'local'], [], 'not "testing"'],
            'stale cached config' => [['config_cached' => true], [], 'configuration is cached'],
            'DB_URL in the environment' => [['env_db_url' => 'mysql://root:x@db.invalid/framework'], [], 'DB_URL'],
            'url on the connection' => [[], ['url' => 'mysql://race@db.invalid/tkt_stay_race'], 'DB_URL'],
            'sqlite' => [['default' => 'sqlite'], ['driver' => 'sqlite'], 'not MySQL/MariaDB'],
            'remote host' => [[], ['host' => 'db.invalid'], 'not a loopback address'],
            'unexpected socket' => [[], ['unix_socket' => '/var/run/mysqld/mysqld.sock'], 'unexpected unix socket'],
            'non-disposable name' => [[], ['database' => 'framework'], 'does not end in _race or _test'],
            'root account' => [[], ['username' => 'root'], 'not a dedicated race/test account'],
            'shared cache' => [['cache' => 'database'], [], 'not the isolated "array" store'],
            // The repository's local .env values (DB_DATABASE=framework, DB_USERNAME=root, CACHE_STORE=database, APP_ENV=local):
            'the local .env' => [['app_env' => 'local', 'cache' => 'database'], ['database' => 'framework', 'username' => 'root', 'port' => '3306'], 'framework'],
        ];
    }

    /** @dataProvider staticMismatches */
    #[\PHPUnit\Framework\Attributes\DataProvider('staticMismatches')]
    public function test_a_configuration_mismatch_is_refused_before_connecting_or_resetting(array $override, array $connection, string $reason): void
    {
        [$refused, $resets, $probes] = $this->attempt($this->good($override, $connection));
        $this->assertNotNull($refused, 'the guard let a mismatched configuration through');
        $this->assertStringContainsString($reason, $refused);
        $this->assertSame(0, $resets, 'a reset ran despite the refusal');
        $this->assertSame(0, $probes, 'the guard connected before the static checks passed');
    }

    public static function serverMismatches(): array
    {
        return [
            'another database in use' => [['database' => 'framework'], 'using database "framework"'],
            'another account' => [['current_user' => 'root@localhost'], 'authenticated as "root@localhost"'],
            'socket instead of TCP' => [['transport' => 'Localhost via UNIX socket'], 'not loopback TCP'],
            'remote TCP' => [['transport' => 'db.invalid via TCP/IP'], 'not loopback TCP'],
            'global privileges' => [['grants' => ['GRANT ALL PRIVILEGES ON *.* TO `race`@`127.0.0.1`']], 'global privileges'],
            'another database reachable' => [['grants' => ['GRANT USAGE ON *.* TO `race`@`127.0.0.1`', 'GRANT SELECT ON `framework`.* TO `race`@`127.0.0.1`']], 'another database (framework.*)'],
            'grant option' => [['grants' => ['GRANT USAGE ON *.* TO `race`@`127.0.0.1`', 'GRANT ALL PRIVILEGES ON `tkt_stay_race`.* TO `race`@`127.0.0.1` WITH GRANT OPTION']], 'can grant privileges'],
        ];
    }

    /** @dataProvider serverMismatches */
    #[\PHPUnit\Framework\Attributes\DataProvider('serverMismatches')]
    public function test_a_live_connection_that_is_not_the_disposable_database_is_refused_before_resetting(array $server, string $reason): void
    {
        [$refused, $resets] = $this->attempt($this->good(), $this->goodServer($server));
        $this->assertStringContainsString($reason, (string) $refused);
        $this->assertSame(0, $resets);
    }

    public function test_a_probe_failure_is_a_refusal(): void
    {
        [$refused, $resets] = $this->attempt($this->good(), fn () => throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->assertStringContainsString('could not be inspected', (string) $refused);
        $this->assertSame(0, $resets);
    }

    public function test_the_facts_come_from_the_booted_configuration_not_only_the_environment(): void
    {
        // The process environment says "mysql + *_race", but the booted configuration resolves elsewhere (synthetic, unreachable).
        putenv(DisposableRaceDatabase::OPT_IN.'=1');
        try {
            config(['database.default' => 'mysql', 'database.connections.mysql.host' => 'db.invalid', 'database.connections.mysql.database' => 'framework',
                'database.connections.mysql.username' => 'root', 'cache.default' => 'database']);
            $facts = DisposableRaceDatabase::facts($this->app);
            [$refused, $resets, $probes] = $this->attempt($facts);
        } finally {
            putenv(DisposableRaceDatabase::OPT_IN);
        }
        $this->assertStringContainsString('db.invalid', (string) $refused);
        $this->assertStringContainsString('framework', (string) $refused);
        $this->assertSame([0, 0], [$resets, $probes]);
        $this->assertArrayNotHasKey('mysql', DB::getConnections(), 'no connection to the mismatched database was opened');
    }

    public function test_the_real_race_test_refuses_without_a_reset_when_opted_in_against_a_wrong_configuration(): void
    {
        // A separate PHP process running the real test class, opted in, with the configuration resolving to an unreachable,
        // non-disposable target (reserved .invalid host). It must refuse in setUp, before migrate:fresh is ever called.
        $p = new Process([PHP_BINARY, 'vendor/bin/phpunit', '--no-coverage', '--filter', 'test_two_checkouts_for_the_last_unit', 'tests/Feature/Mysql/StayConcurrencyMysqlTest.php'],
            base_path(), [DisposableRaceDatabase::OPT_IN => '1', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => 'db.invalid', 'DB_PORT' => '3306', 'DB_DATABASE' => 'framework',
                'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'x', 'CACHE_STORE' => 'database', 'APP_ENV' => 'testing']);
        $p->setTimeout(120)->run();
        $out = $p->getOutput().$p->getErrorOutput();
        $this->assertStringContainsString('Refusing to reset or race on this database', $out);
        $this->assertStringContainsString('db.invalid', $out);
        $this->assertStringNotContainsString('SQLSTATE', $out, 'the refused run must not even try to connect');
        $this->assertStringNotContainsString('getaddrinfo', $out);
    }
}
