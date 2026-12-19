<?php

namespace Tests\Feature\Mysql;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\DisposableRaceDatabase;
use Tests\TestCase;

/**
 * Diagnostic only (kept apart from the six race cases): which engine, version and isolation level the race tests ran on.
 * Read-only; same opt-in and guard as the race tests.
 */
class StayDatabaseDiagnosticsMysqlTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv(DisposableRaceDatabase::OPT_IN) !== '1') {
            $this->markTestSkipped('Opt in with '.DisposableRaceDatabase::OPT_IN.'=1 on a disposable MySQL/MariaDB database.');
        }
        parent::setUp();
        try {
            DisposableRaceDatabase::resetIfSafe(DisposableRaceDatabase::facts($this->app), [DisposableRaceDatabase::class, 'probe'], fn () => null);
        } catch (RuntimeException $e) {
            $this->fail($e->getMessage());
        }
    }

    /** MySQL 8 has only transaction_isolation; MariaDB before 11.1 has only tx_isolation. An engine with neither is reported as such. */
    public static function isolationLevel(): array
    {
        foreach (['transaction_isolation', 'tx_isolation'] as $var) {
            try {
                return [$var, (string) DB::selectOne("SELECT @@SESSION.{$var} AS l")->l];
            } catch (QueryException) {
                // not supported by this engine: try the next name
            }
        }

        return [null, null];
    }

    public function test_engine_version_and_isolation_level(): void
    {
        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        [$var, $level] = self::isolationLevel();
        fwrite(STDOUT, "\n  engine: {$version} · isolation: ".($level ?? 'UNKNOWN (neither transaction_isolation nor tx_isolation is supported)').($var ? " (@@{$var})" : '')."\n");
        if ($level === null) {
            $this->markTestIncomplete('This engine reports no isolation level variable; the race results must be read with that in mind.');
        }
        $this->assertMatchesRegularExpression('/^(READ-UNCOMMITTED|READ-COMMITTED|REPEATABLE-READ|SERIALIZABLE)$/', $level);
    }
}
