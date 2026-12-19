<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;
use Throwable;

/**
 * Guard for the accommodation race tests, which WIPE their database (migrate:fresh) and run worker processes against it.
 *
 * It runs AFTER the application has booted (so it sees the configuration that will really be used, not only the process
 * environment) and BEFORE any reset. Every condition must hold, otherwise nothing destructive happens:
 *
 *  - explicit opt-in: STAY_RACE_TESTS=1;
 *  - APP_ENV is "testing" (never production) and the configuration is not cached (a cached config ignores the environment);
 *  - no DB_URL / DATABASE_URL and no "url" on the connection (it would override host and database);
 *  - the default connection is mysql/mariadb, on a loopback host over TCP; no unix socket unless it is exactly STAY_RACE_SOCKET;
 *  - the database name ends in _race or _test; the account is a dedicated one (not root/admin, name contains "race" or "test");
 *  - the cache store is "array" (per process, nothing shared is touched or flushed);
 *  - then, on the live connection: DATABASE() is that database, CURRENT_USER() is that account, the connection really is
 *    loopback TCP (or the allowed socket), and the account's grants reach ONLY that database (USAGE on *.*).
 *
 * The connection is probed only after every static check passed, so a misconfiguration never even connects elsewhere.
 */
final class DisposableRaceDatabase
{
    public const OPT_IN = 'STAY_RACE_TESTS';

    private const LOOPBACK = ['127.0.0.1', 'localhost', '::1'];

    /** Facts about the booted application (static part). The live probe is added by probe(). */
    public static function facts(Application $app): array
    {
        $default = (string) config('database.default');

        return [
            'opt_in' => getenv(self::OPT_IN),
            'allowed_socket' => getenv('STAY_RACE_SOCKET') ?: null,
            'env_db_url' => getenv('DB_URL') ?: (getenv('DATABASE_URL') ?: null),
            'app_env' => (string) $app->environment(),
            'config_cached' => $app->configurationIsCached(),
            'default' => $default,
            'connection' => (array) config('database.connections.'.$default, []),
            'cache' => (string) config('cache.default'),
        ];
    }

    /** @return list<string> reasons to refuse (empty when every static condition holds) */
    public static function staticProblems(array $f): array
    {
        $p = [];
        $c = $f['connection'] ?? [];
        if (($f['opt_in'] ?? null) !== '1') {
            $p[] = 'not opted in (set '.self::OPT_IN.'=1 for a disposable database only)';
        }
        if (($f['app_env'] ?? '') !== 'testing') {
            $p[] = 'APP_ENV is "'.($f['app_env'] ?? '').'", not "testing"';
        }
        if (! empty($f['config_cached'])) {
            $p[] = 'the configuration is cached (bootstrap/cache/config.php): run php artisan config:clear first';
        }
        if (! empty($f['env_db_url']) || ! empty($c['url'])) {
            $p[] = 'a DB_URL / DATABASE_URL is set and would override the host and database';
        }
        if (! in_array($c['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $p[] = 'the default connection "'.($f['default'] ?? '').'" is not MySQL/MariaDB';
        }
        if (! in_array((string) ($c['host'] ?? ''), self::LOOPBACK, true)) {
            $p[] = 'the host "'.($c['host'] ?? '').'" is not a loopback address';
        }
        $socket = (string) ($c['unix_socket'] ?? '');
        if ($socket !== '' && $socket !== (string) ($f['allowed_socket'] ?? '')) {
            $p[] = 'an unexpected unix socket is configured ('.$socket.')';
        }
        if (! preg_match('/^[A-Za-z0-9_]+_(race|test)$/', (string) ($c['database'] ?? ''))) {
            $p[] = 'the database "'.($c['database'] ?? '').'" does not end in _race or _test';
        }
        $user = strtolower((string) ($c['username'] ?? ''));
        if (in_array($user, ['', 'root', 'admin', 'forge', 'sail', 'mysql', 'mariadb'], true) || ! preg_match('/race|test/', $user)) {
            $p[] = 'the account "'.($c['username'] ?? '').'" is not a dedicated race/test account';
        }
        if (($f['cache'] ?? '') !== 'array') {
            $p[] = 'the cache store is "'.($f['cache'] ?? '').'", not the isolated "array" store';
        }

        return $p;
    }

    /** Reads the live connection: database, account, transport and grants. Only called after staticProblems() is empty. */
    public static function probe(): array
    {
        $db = \Illuminate\Support\Facades\DB::connection();
        $pdo = $db->getPdo();

        return [
            'database' => (string) $db->selectOne('SELECT DATABASE() AS d')->d,
            'current_user' => (string) $db->selectOne('SELECT CURRENT_USER() AS u')->u,
            'transport' => (string) $pdo->getAttribute(\PDO::ATTR_CONNECTION_STATUS),
            'grants' => array_map(fn ($row) => (string) array_values((array) $row)[0], $db->select('SHOW GRANTS')),
        ];
    }

    /** @return list<string> reasons to refuse from the live probe */
    public static function serverProblems(array $f, array $s): array
    {
        $p = [];
        $c = $f['connection'] ?? [];
        if (($s['database'] ?? null) !== ($c['database'] ?? '')) {
            $p[] = 'the connection is using database "'.($s['database'] ?? '').'", not "'.($c['database'] ?? '').'"';
        }
        $user = explode('@', (string) ($s['current_user'] ?? ''))[0];
        if ($user !== (string) ($c['username'] ?? '')) {
            $p[] = 'the connection is authenticated as "'.($s['current_user'] ?? '').'"';
        }
        $transport = strtolower((string) ($s['transport'] ?? ''));
        $viaSocket = str_contains($transport, 'socket');
        if ($viaSocket ? empty($f['allowed_socket']) : (! str_contains($transport, 'tcp') || ! preg_match('/^(127\.0\.0\.1|localhost|::1)\b/', $transport))) {
            $p[] = 'the live connection is "'.($s['transport'] ?? '').'", not loopback TCP (or the allowed socket)';
        }
        $db = (string) ($c['database'] ?? '');
        foreach ((array) ($s['grants'] ?? []) as $g) {
            if (preg_match('/^GRANT\s+(.+?)\s+ON\s+(\S+)\s+TO/i', $g, $m) !== 1) {
                continue; // e.g. GRANT role TO user, PROXY: no object privileges
            }
            $target = str_replace(['`', '"'], '', $m[2]);
            if ($target === '*.*') {
                if (strtoupper(trim($m[1])) !== 'USAGE') {
                    $p[] = 'the account has global privileges ('.trim($m[1]).' ON *.*)';
                }
            } elseif (! preg_match('/^'.preg_quote($db, '/').'\./', $target)) {
                $p[] = 'the account can reach another database ('.$target.')';
            }
            if (stripos($g, 'WITH GRANT OPTION') !== false) {
                $p[] = 'the account can grant privileges';
            }
        }

        return $p;
    }

    /**
     * Runs $reset (the destructive step) only when every check passes; otherwise throws and $reset is never called.
     *
     * @param  callable():array  $probe  live probe (stubbed in tests)
     * @param  callable():void  $reset  destructive reset (stubbed in tests)
     */
    public static function resetIfSafe(array $facts, callable $probe, callable $reset): void
    {
        $problems = self::staticProblems($facts);
        if ($problems === []) {
            try {
                $problems = self::serverProblems($facts, $probe());
            } catch (Throwable $e) {
                $problems = ['the database could not be inspected: '.$e->getMessage()];
            }
        }
        if ($problems !== []) {
            throw new RuntimeException("Refusing to reset or race on this database:\n - ".implode("\n - ", $problems));
        }
        $reset();
    }
}
