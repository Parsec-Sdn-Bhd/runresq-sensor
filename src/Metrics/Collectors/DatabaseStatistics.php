<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use Illuminate\Database\Connection;
use Throwable;

/**
 * The database's cumulative statistics (deadlocks, cache hits and reads) and a read host's replication state, each read capped like the rest of {@see DatabaseCollector} and each failing ALONE. A read the server
 * refuses for lack of permission is remembered for a day ({@see self::DENIED_SECONDS}) and not tried again; a total above {@see self::LIMIT} is left out (the hub's bound would refuse the whole batch). What is kept
 * (the denials, and which read hosts (by a hash of host and port) have shown a running receiver) is in one small file; no host name is ever sent.
 */
final class DatabaseStatistics
{
    public const DENIED_SECONDS = 86400;

    /** The hub's bound for a running total. */
    public const LIMIT = 1_000_000_000_000_000;

    /** @return array<string, int> metric => total, only what could be read */
    public static function primary(Connection $db, string $driver, ?string $state, int $now): array
    {
        $kept = self::kept($state);
        $out = [];
        if ($driver === 'pgsql') {
            $row = self::guarded($kept, 'pg_stat', $now, fn (): mixed => DatabaseCollector::capped($db, DatabaseCollector::TIMEOUT_MS, fn (): mixed => $db->selectOne('select deadlocks, blks_hit, blks_read from pg_stat_database where datname = current_database()')));
            $row = (array) ($row ?? []);
            $out = ['db.deadlocks_total' => $row['deadlocks'] ?? null, 'db.cache_hits_total' => $row['blks_hit'] ?? null, 'db.cache_reads_total' => $row['blks_read'] ?? null];
        } else {
            $maria = DatabaseCollector::isMariaDb($db);
            $table = $maria ? 'information_schema.global_status' : 'performance_schema.global_status';
            $names = "'Innodb_buffer_pool_read_requests', 'Innodb_buffer_pool_reads'".($maria ? ", 'Innodb_deadlocks'" : '');
            $rows = self::guarded($kept, 'status', $now, fn (): mixed => $db->select(DatabaseCollector::cappedSelect($db, "variable_name as n, variable_value as v from $table where variable_name in ($names)", DatabaseCollector::TIMEOUT_MS)));
            $by = [];
            foreach ((array) ($rows ?? []) as $r) {
                $r = (array) $r;
                $by[(string) ($r['n'] ?? $r['N'] ?? '')] = $r['v'] ?? $r['V'] ?? null;
            }
            // `Innodb_buffer_pool_read_requests` COUNTS the misses too: the hits are the requests less the reads.
            $requests = $by['Innodb_buffer_pool_read_requests'] ?? null;
            $reads = $by['Innodb_buffer_pool_reads'] ?? null;
            $out = [
                'db.cache_hits_total' => is_numeric($requests) && is_numeric($reads) ? max(0, (int) $requests - (int) $reads) : null,
                'db.cache_reads_total' => $reads,
                'db.deadlocks_total' => $maria ? ($by['Innodb_deadlocks'] ?? null) : null,
            ];
            if (! $maria) {
                $row = self::guarded($kept, 'metrics', $now, fn (): mixed => $db->selectOne(DatabaseCollector::cappedSelect($db, "`count` as v from information_schema.innodb_metrics where name = 'lock_deadlocks' and status = 'enabled'", DatabaseCollector::TIMEOUT_MS)));
                $out['db.deadlocks_total'] = ((array) ($row ?? []))['v'] ?? null;
            }
        }
        self::keep($state, $kept);

        return self::clean($out);
    }

    /**
     * One read host. Nothing at all unless it IS a replica (PostgreSQL: in recovery; MySQL and MariaDB: a replica status row). Lag and stopped both need a receiver seen on that host. The lag is 0 only when everything received is replayed and the receiver runs: an idle
     * primary's last-transaction clock would read as growing lag. The stopped flag needs a receiver seen before ($memoryKey in the kept state), so a standby fed from an archive never reads as stopped.
     *
     * @return array<string, int>
     */
    public static function replica(Connection $db, string $driver, string $name, ?string $state, int $now, ?string $memoryKey = null): array
    {
        $memoryKey ??= $name;
        $kept = self::kept($state);
        $out = $driver === 'pgsql' ? self::postgresReplica($db, $memoryKey, $kept) : self::mysqlReplica($db, $name, $kept, $now);
        self::keep($state, $kept);

        return self::clean($out);
    }

    /** @param  array<string, mixed>  $kept @return array<string, mixed> */
    private static function postgresReplica(Connection $db, string $name, array &$kept): array
    {
        $row = (array) (DatabaseCollector::capped($db, DatabaseCollector::TIMEOUT_MS, fn (): mixed => $db->selectOne('select pg_is_in_recovery() as rec,
            (select status from pg_stat_wal_receiver limit 1) as receiver,
            (pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn()) as caught_up,
            extract(epoch from now() - pg_last_xact_replay_timestamp()) as lag,
            extract(epoch from current_setting(\'recovery_min_apply_delay\')::interval) as delay')) ?? []);
        if (! self::yes($row['rec'] ?? null)) {
            return [];
        }
        $running = ($row['receiver'] ?? null) === 'streaming';
        if (($row['receiver'] ?? null) !== null) {
            $kept['receiver'][$name] = 1; // keyed by the caller's memory key (a hash of the host and port), never by position
        }
        $out = [];
        // Both readings need a receiver seen on this host: a standby fed from archives has none, and the age of its last replayed transaction (behind a quiet primary) grows for ever without being a fault.
        // The lag is read only while the receiver streams; a stopped one says "stopped" and nothing else.
        if (isset($kept['receiver'][$name])) {
            $out['db.replica_stopped'] = $running ? 0 : 1;
            // With a delay set on purpose there is no lag figure: the next write after a quiet spell is held back for the whole delay, and reads as far behind as the spell was long.
            if ($running && (float) ($row['delay'] ?? 0) <= 0) {
                if (self::yes($row['caught_up'] ?? null)) {
                    $out['db.replica_lag_seconds'] = 0;
                } elseif (is_numeric($row['lag'] ?? null)) {
                    $out['db.replica_lag_seconds'] = max(0, (int) round((float) $row['lag']));
                }
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $kept @return array<string, mixed> */
    private static function mysqlReplica(Connection $db, string $name, array &$kept, int $now): array
    {
        $maria = DatabaseCollector::isMariaDb($db);
        try {
            $db->statement($maria ? 'set session max_statement_time = 1' : 'set session max_execution_time = 1000');
        } catch (Throwable) {
            // a session without the cap is still read; the connect timeout bounds the rest
        }
        $rows = null;
        foreach (['show replica status', 'show slave status'] as $sql) {
            try {
                $rows = $db->select($sql);

                break;
            } catch (Throwable) {
                $rows = null;
            }
        }
        $row = array_change_key_case((array) ($rows[0] ?? []), CASE_LOWER);
        if ($row === []) {
            return []; // no row: not a replica, nothing to say
        }
        $pick = fn (string ...$keys): mixed => array_values(array_filter(array_map(fn (string $k): mixed => $row[strtolower($k)] ?? null, $keys), fn (mixed $v): bool => $v !== null))[0] ?? null;
        $io = $pick('Replica_IO_Running', 'Slave_IO_Running');
        $sql = $pick('Replica_SQL_Running', 'Slave_SQL_Running');
        $behind = $pick('Seconds_Behind_Source', 'Seconds_Behind_Master');
        $out = ['db.replica_stopped' => strtolower((string) $io) === 'yes' && strtolower((string) $sql) === 'yes' ? 0 : 1];
        if (is_numeric($behind)) {
            // Less the delay set on purpose (SOURCE_DELAY; MariaDB's MASTER_DELAY shows under the same name).
            $out['db.replica_lag_seconds'] = max(0, (int) $behind - (int) $pick('SQL_Delay'));
        }

        return $out;
    }

    private static function yes(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true';
    }

    /**
     * One read: skipped for a day after the server said no, and a failure of any kind is no reading.
     *
     * @param  array<string, mixed>  $kept
     * @param  callable(): mixed  $read
     */
    private static function guarded(array &$kept, string $key, int $now, callable $read): mixed
    {
        if ((int) ($kept['denied'][$key] ?? 0) > $now) {
            return null;
        }
        try {
            return $read();
        } catch (Throwable $e) {
            if (preg_match('/permission denied|access denied|SQLSTATE\[42501\]|\b(1044|1045|1142|1227|1370)\b/i', $e->getMessage()) === 1) {
                $kept['denied'][$key] = $now + self::DENIED_SECONDS;
            }

            return null;
        }
    }

    /** Whole numbers only, none above the hub's bound. @param  array<string, mixed>  $values @return array<string, int> */
    private static function clean(array $values): array
    {
        $out = [];
        foreach ($values as $metric => $value) {
            if (is_numeric($value) && (float) $value >= 0 && (float) $value <= self::LIMIT) {
                $out[$metric] = (int) $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function kept(?string $state): array
    {
        $raw = $state !== null && is_file($state) ? @file_get_contents($state) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $kept */
    private static function keep(?string $state, array $kept): void
    {
        if ($state === null) {
            return;
        }
        $dir = dirname($state);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $tmp = $state.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($kept)) !== false) {
            @rename($tmp, $state);
        }
    }
}
