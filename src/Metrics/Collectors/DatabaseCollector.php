<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RunResq\Sensor\Metrics\Collector;
use RunResq\Sensor\Metrics\MetricCatalog;
use Throwable;

/**
 * Read-only statements on the host's default connection (no new credential). pgsql and mysql only; any other driver reports nothing. The ping, connection count and size are the original three; the connection
 * limit, the long-running statements (active past {@see self::LONG_SECONDS}) and the sessions waiting on a lock are each capped at {@see self::TIMEOUT_MS} by the server and fail ALONE: an error or a timeout costs
 * only those readings, never the others. Both counts see what the host's database user may see (another role's sessions are hidden without `pg_read_all_stats` / `PROCESS`).
 */
final class DatabaseCollector implements Collector
{
    public const LONG_SECONDS = 30;

    public const TIMEOUT_MS = 1000;

    /** Seconds between two reads of the database's size. */
    public const SIZE_EVERY = 3600;

    /** Per process: whether the server behind a connection (by name) is MariaDB, whatever the Laravel driver says. @var array<string, bool> */
    private static array $mariaDb = [];

    /**
     * @param  (Closure(): bool)|null  $gated  whether the {@see MetricCatalog::GATED} readings may be taken (false while the hub refuses them: the three reads are then not run at all); null = always
     * @param  string|null  $sizeState  where the size reading is kept, so the size is read once an hour (and the kept value sent in between); null = read every time
     * @param  (Closure(): int)|null  $clock  unix seconds
     * @param  (Closure(): bool)|null  $extraGated  whether the {@see MetricCatalog::GATED_GROUPS} `db_extra_stats` readings (deadlocks, cache) may be taken; null = never (the group has its own refusal memory)
     * @param  string|null  $statsState  where {@see DatabaseStatistics} keeps its denials; null = nothing kept
     */
    public function __construct(private readonly ?Closure $gated = null, private readonly ?string $sizeState = null, private readonly ?Closure $clock = null, private readonly ?Closure $extraGated = null, private readonly ?string $statsState = null) {}

    public function collect(): array
    {
        return self::read(DB::connection(), null, $this->gated === null || ($this->gated)(), $this->sizeState, $this->clock, $this->extraGated !== null && ($this->extraGated)(), $this->statsState);
    }

    /**
     * One connection's readings under {@see self::subject}: the ping, the client connection count and the size are each capped at {@see self::TIMEOUT_MS} by the server and each fails ALONE; only when every
     * one of them fails does the first error rise (the sampler counts it). The size is read once an hour ({@see self::SIZE_EVERY}): in between the kept value is sent, size moves slowly.
     *
     * @param  (Closure(): int)|null  $clock
     * @return list<array{0: string, 1: ?string, 2: int|float}>
     */
    public static function read(Connection $db, ?string $subject, bool $gated, ?string $sizeState, ?Closure $clock = null, bool $extra = false, ?string $statsState = null): array
    {
        $driver = $db->getDriverName();
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return [];
        }
        $db->getPdo(); // connect once, first: a server that is not there fails here, once, and not once per reading
        $out = [];
        $failure = null;
        $take = function (string $metric, callable $read) use (&$out, &$failure, $subject): void {
            try {
                $value = $read();
                if (is_numeric($value)) {
                    $out[] = [$metric, $subject, $metric === 'db.ping_ms' ? $value + 0 : (int) $value];
                }
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        };
        $take('db.ping_ms', fn (): float => self::ping($db, $driver));
        $take('db.connections', fn (): mixed => self::connections($db, $driver));
        $take('db.size_bytes', fn (): mixed => self::size($db, $driver, $subject, $sizeState, $clock));
        if ($out === [] && $failure !== null) {
            throw $failure;
        }
        if (! $gated) {
            return $out;
        }
        foreach ($driver === 'pgsql' ? self::postgres($db) : self::mysql($db) as $metric => $value) {
            if (is_numeric($value)) {
                $out[] = [$metric, $subject, (int) $value];
            }
        }
        if ($extra) {
            foreach (DatabaseStatistics::primary($db, $driver, $statsState, $clock === null ? time() : $clock()) as $metric => $value) {
                $out[] = [$metric, $subject, $value];
            }
        }

        return $out;
    }

    private static function ping(Connection $db, string $driver): float
    {
        if ($driver === 'pgsql') {
            return self::capped($db, self::TIMEOUT_MS, fn (): float => self::timed(fn (): mixed => $db->select('select 1')));
        }

        $sql = self::cappedSelect($db, '1 as v', self::TIMEOUT_MS); // asks which server this is (once) BEFORE the clock starts

        return self::timed(fn (): mixed => $db->selectOne($sql));
    }

    /** @param  callable(): mixed  $run */
    private static function timed(callable $run): float
    {
        $started = hrtime(true);
        $run();

        return round((hrtime(true) - $started) / 1_000_000, 2);
    }

    /**
     * Every client connection, not only this database's, because the server's limit is shared. Postgres: one capped count. MySQL and MariaDB (the server, not the driver's name): the status table that can take a cap
     * (MySQL's performance_schema.global_status, MariaDB's information_schema.global_status under `max_statement_time`), and where that is off or not allowed, today's `show status`, which cannot take one: the
     * connection count must not be lost, or the alert for running out of connections never fires.
     */
    private static function connections(Connection $db, string $driver): mixed
    {
        if ($driver === 'pgsql') {
            return ((array) (self::capped($db, self::TIMEOUT_MS, fn (): mixed => $db->selectOne("select count(*) as v from pg_stat_activity where backend_type = 'client backend'")) ?? []))['v'] ?? null;
        }
        $table = self::isMariaDb($db) ? 'information_schema.global_status' : 'performance_schema.global_status';
        $count = self::quietly(fn (): mixed => ((array) ($db->selectOne(self::cappedSelect($db, "variable_value as v from $table where variable_name = 'Threads_connected'", self::TIMEOUT_MS)) ?? []))['v'] ?? null);
        if (is_numeric($count)) {
            return $count;
        }
        $row = (array) ($db->selectOne("show status like 'Threads_connected'") ?? []);

        return $row['Value'] ?? $row['value'] ?? null;
    }

    /** @param  (Closure(): int)|null  $clock */
    private static function size(Connection $db, string $driver, ?string $subject, ?string $state, ?Closure $clock): mixed
    {
        $now = $clock === null ? time() : $clock();
        $key = $subject ?? '';
        $kept = $state === null ? [] : self::kept($state);
        if (isset($kept[$key]['at'], $kept[$key]['value']) && $now - $kept[$key]['at'] < self::SIZE_EVERY && $now >= $kept[$key]['at']) {
            return $kept[$key]['value'];
        }
        $row = $driver === 'pgsql'
            ? self::capped($db, self::TIMEOUT_MS, fn (): mixed => $db->selectOne('select pg_database_size(current_database()) as v'))
            : $db->selectOne(self::cappedSelect($db, 'coalesce(sum(data_length + index_length), 0) as v from information_schema.tables where table_schema = database()', self::TIMEOUT_MS));
        $value = ((array) ($row ?? []))['v'] ?? null;
        if ($state !== null && is_numeric($value)) {
            $kept[$key] = ['at' => $now, 'value' => (int) $value];
            $tmp = $state.'.'.getmypid().'.tmp';
            if (@file_put_contents($tmp, (string) json_encode($kept)) !== false) {
                @rename($tmp, $state);
            }
        }

        return $value;
    }

    /** @return array<string, array{at?: int, value?: int}> */
    private static function kept(string $state): array
    {
        $raw = is_file($state) ? @file_get_contents($state) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        $kept = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $entry) {
            if (is_array($entry) && is_int($entry['at'] ?? null) && is_int($entry['value'] ?? null)) {
                $kept[(string) $key] = ['at' => $entry['at'], 'value' => $entry['value']]; // a damaged entry is dropped, so the size is read again
            }
        }

        return $kept;
    }

    /** One statement under the cap. @return array<string, mixed> */
    private static function postgres(Connection $db): array
    {
        $long = self::LONG_SECONDS;
        $r = (array) (self::quietly(fn (): mixed => self::capped($db, self::TIMEOUT_MS, fn (): mixed => $db->selectOne("select current_setting('max_connections')::int as connections_max,
            (select count(*) from pg_stat_activity where datname = current_database() and backend_type = 'client backend' and state = 'active' and pid <> pg_backend_pid() and query_start < now() - interval '{$long} seconds') as long_queries,
            (select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock') as locks_waiting"))) ?? []);

        return ['db.connections_max' => $r['connections_max'] ?? null, 'db.long_queries' => $r['long_queries'] ?? null, 'db.locks_waiting' => $r['locks_waiting'] ?? null];
    }

    /**
     * Postgres: $read under `SET LOCAL statement_timeout`, inside a transaction (a savepoint when the host is in one) that is always ROLLED BACK: the reads write nothing, and a rollback is what undoes a SET LOCAL
     * at either level, so the cap never outlives the read and a timed-out read leaves the host's transaction usable.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function capped(Connection $db, int $ms, callable $read): mixed
    {
        $db->beginTransaction();
        try {
            $db->statement('set local statement_timeout = '.$ms);

            return $read();
        } finally {
            $db->rollBack();
        }
    }

    /**
     * Long statements: client threads running a `Query` (system and replication threads are `system user` or another command). Lock waits are InnoDB ROW-lock waits: MySQL's performance_schema `data_lock_waits`
     * while performance_schema is on (off, the table answers empty, which would read as 0), else `information_schema.innodb_lock_waits` (MySQL 5.7, MariaDB), else no reading. @return array<string, mixed>
     */
    private static function mysql(Connection $db): array
    {
        $long = self::LONG_SECONDS;
        $r = (array) (self::quietly(fn (): mixed => $db->selectOne(self::cappedSelect($db, "@@max_connections as connections_max, @@performance_schema as ps,
            (select count(*) from information_schema.processlist where command = 'Query' and user <> 'system user' and time > {$long} and id <> connection_id()) as long_queries", self::TIMEOUT_MS))) ?? []);
        $locks = null;
        if (! self::isMariaDb($db) && (int) ($r['ps'] ?? 0) === 1) {
            $locks = self::quietly(fn (): mixed => $db->selectOne(self::cappedSelect($db, 'count(distinct requesting_thread_id) as v from performance_schema.data_lock_waits', self::TIMEOUT_MS)));
        }
        $locks ??= self::quietly(fn (): mixed => $db->selectOne(self::cappedSelect($db, 'count(distinct requesting_trx_id) as v from information_schema.innodb_lock_waits', self::TIMEOUT_MS)));

        return ['db.connections_max' => $r['connections_max'] ?? null, 'db.long_queries' => $r['long_queries'] ?? null, 'db.locks_waiting' => ((array) ($locks ?? []))['v'] ?? null];
    }

    /**
     * MySQL / MariaDB: `select $select` stopped by the server after $ms. The syntax follows the SERVER, not the driver name (a MariaDB server is often reached through the `mysql` driver, and it ignores MySQL's
     * hint as a comment): MariaDB's SET STATEMENT max_statement_time (seconds), else MySQL's MAX_EXECUTION_TIME hint.
     */
    public static function cappedSelect(Connection $db, string $select, int $ms): string
    {
        return self::isMariaDb($db)
            ? 'set statement max_statement_time = '.($ms / 1000).' for select '.$select
            : 'select /*+ MAX_EXECUTION_TIME('.$ms.') */ '.$select;
    }

    /** Whether the server is MariaDB (`version()` says so), asked once per connection name and process; the `mariadb` driver needs no question. */
    public static function isMariaDb(Connection $db): bool
    {
        if ($db->getDriverName() === 'mariadb') {
            return true;
        }
        $name = (string) $db->getName();

        return self::$mariaDb[$name] ??= str_contains((string) (((array) ($db->selectOne('select version() as v') ?? []))['v'] ?? ''), 'MariaDB');
    }

    /** A read that fails or times out is no reading. @param  callable(): mixed  $read */
    private static function quietly(callable $read): mixed
    {
        try {
            return $read();
        } catch (Throwable) {
            return null;
        }
    }
}
