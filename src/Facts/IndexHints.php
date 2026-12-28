<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RunResq\Sensor\Metrics\Collectors\DatabaseCollector;
use Throwable;

/**
 * Indexes worth a look, for the daily facts document's `index_hints`: names only, at most {@see FactsSchema::MAX_HINTS}. Two kinds. `unused`: an index no query has used since the counting began, left out when it is a
 * primary key or unique (it enforces a rule), when its table has fewer than {@see self::MIN_ROWS} rows, or when the counting is younger than {@see self::MIN_DAYS} days. `missing_fk` (PostgreSQL): a foreign key on a table
 * of at least that many rows with no index leading with its columns. MySQL and MariaDB: only the unused kind, only where the `sys` schema can be read, and the counting starts at the server's start. Each statement is capped
 * at {@see self::TIMEOUT_MS} by the server; any failure, or a server it cannot read, is no list (null), never an error into the host. An empty list means it looked and found none.
 */
final class IndexHints
{
    public const TIMEOUT_MS = 2000;

    public const MIN_ROWS = 10_000;

    public const MIN_DAYS = 30;

    /** How many candidates of each kind are read before the first-seen rule and the cap of the list. */
    public const CANDIDATES = 100;

    /** @return list<array{kind: string, table: string, index: string, since?: string}>|null */
    public static function list(int $minRows = self::MIN_ROWS, int $minDays = self::MIN_DAYS, ?string $state = null, ?int $now = null): ?array
    {
        try {
            $db = DB::connection();
            $driver = $db->getDriverName();
            // More candidates than the list holds: an index that is too new to name must not crowd out an older one.
            $rows = match (true) {
                $driver === 'pgsql' => self::postgres($db, $minRows, $minDays, self::CANDIDATES),
                in_array($driver, ['mysql', 'mariadb'], true) => self::mysql($db, $minRows, $minDays, self::CANDIDATES),
                default => null,
            };
            if ($rows === null) {
                return null;
            }
            $rows = self::matured($rows, $state, $minDays, $now ?? time());
            $out = [];
            $kinds = [];
            foreach ($rows as $row) {
                $kinds[$row['kind']] = ($kinds[$row['kind']] ?? 0) + 1;
                // PostgreSQL has two kinds: each takes at most half the list; MySQL and MariaDB have one and take all of it.
                $cap = $driver === 'pgsql' ? intdiv(FactsSchema::MAX_HINTS, 2) : FactsSchema::MAX_HINTS;
                if ($kinds[$row['kind']] <= $cap && FactsSchema::hintRow($row)) {
                    $out[] = $row;
                }
            }

            return array_slice($out, 0, FactsSchema::MAX_HINTS);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array{kind: string, table: string, index: string, since?: string}> */
    private static function postgres(Connection $db, int $minRows, int $minDays, int $half = FactsSchema::MAX_HINTS / 2): array
    {

        return DatabaseCollector::capped($db, self::TIMEOUT_MS, function () use ($db, $minRows, $minDays, $half): array {
            // The counting began at the last reset of the database's statistics, else at the server's start (a start can only be later than the true beginning, so a date shown is never earlier than the truth).
            $unused = $db->select("select case when n.nspname = 'public' then s.relname else n.nspname || '.' || s.relname end as tbl, s.indexrelname as idx,
                    to_char(coalesce(d.stats_reset, pg_postmaster_start_time()) at time zone 'UTC', 'YYYY-MM-DD') as since
                from pg_stat_user_indexes s
                join pg_index i on i.indexrelid = s.indexrelid
                join pg_class c on c.oid = s.relid
                join pg_namespace n on n.oid = c.relnamespace
                cross join (select stats_reset from pg_stat_database where datname = current_database()) d
                where s.idx_scan = 0 and not i.indisprimary and not i.indisunique and greatest(c.reltuples, 0) >= ?
                    and coalesce(d.stats_reset, pg_postmaster_start_time()) <= now() - make_interval(days => ?)
                order by pg_relation_size(s.indexrelid) desc, s.indexrelid limit {$half}", [$minRows, $minDays]);
            $missing = $db->select("select case when n.nspname = 'public' then t.relname else n.nspname || '.' || t.relname end as tbl, k.conname as idx
                from pg_constraint k
                join pg_class t on t.oid = k.conrelid
                join pg_namespace n on n.oid = t.relnamespace
                where k.contype = 'f' and greatest(t.reltuples, 0) >= ? and n.nspname not in ('pg_catalog', 'information_schema')
                    and not exists (select 1 from pg_index i where i.indrelid = k.conrelid and i.indisvalid
                        and (string_to_array(i.indkey::text, ' ')::int2[])[1:cardinality(k.conkey)] @> k.conkey)
                order by t.reltuples desc, k.oid limit {$half}", [$minRows]);

            return [...self::rows('unused', $unused), ...self::rows('missing_fk', $missing)];
        });
    }

    /** @return list<array{kind: string, table: string, index: string, since?: string}>|null null where `sys` cannot be read */
    private static function mysql(Connection $db, int $minRows, int $minDays, int $limit = FactsSchema::MAX_HINTS): ?array
    {
        $uptime = ((array) ($db->selectOne(DatabaseCollector::cappedSelect($db, "variable_value as v from performance_schema.global_status where variable_name = 'Uptime'", self::TIMEOUT_MS)) ?? []))['v'] ?? null;
        if (! is_numeric($uptime)) {
            return null;
        }
        if ((int) $uptime < $minDays * 86400) {
            return []; // the counters began at the server's start: too young to say
        }
        $since = gmdate('Y-m-d', time() - (int) $uptime);
        $rows = $db->select(DatabaseCollector::cappedSelect($db, "u.object_name as tbl, u.index_name as idx from sys.schema_unused_indexes u
            join information_schema.tables t on t.table_schema = u.object_schema and t.table_name = u.object_name
            where u.object_schema = database() and t.table_rows >= {$minRows}
                and exists (select 1 from information_schema.statistics s where s.table_schema = u.object_schema and s.table_name = u.object_name and s.index_name = u.index_name and s.non_unique = 1)
            order by t.table_rows desc, u.index_name limit {$limit}", self::TIMEOUT_MS));

        return self::rows('unused', $rows, $since);
    }

    /**
     * The sensor's own memory of when it first saw each unused-index candidate (key: a hash of table and index, value: the day), so an index created after the statistics began is not named for the older reset date: an unused index is
     * kept only when BOTH the statistics and the sensor's own sight of it are `$minDays` old, and the date shown is the later of the two. An index that stops being a candidate is forgotten. No state path: no memory, no filter.
     *
     * @param  list<array{kind: string, table: string, index: string, since?: string}>  $rows
     * @return list<array{kind: string, table: string, index: string, since?: string}>
     */
    private static function matured(array $rows, ?string $state, int $minDays, int $now): array
    {
        if ($state === null) {
            return $rows;
        }
        $raw = is_file($state) ? @file_get_contents($state) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $known = is_array($decoded) ? $decoded : [];
        $today = gmdate('Y-m-d', $now);
        $floor = gmdate('Y-m-d', $now - $minDays * 86400);
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            if ($row['kind'] !== 'unused') {
                $out[] = $row;

                continue;
            }
            $key = sha1($row['table'].'.'.$row['index']);
            $first = is_string($known[$key] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $known[$key]) === 1 ? $known[$key] : $today;
            $seen[$key] = $first;
            if ($first <= $floor) {
                $row['since'] = max($row['since'] ?? '', $first);
                $out[] = $row;
            }
        }
        if ($seen !== $known) {
            $dir = dirname($state);
            if (is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir)) {
                $tmp = $state.'.'.getmypid().'.tmp';
                if (@file_put_contents($tmp, (string) json_encode($seen)) !== false) {
                    @rename($tmp, $state);
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{kind: string, table: string, index: string, since?: string}>
     */
    private static function rows(string $kind, array $rows, ?string $fallbackSince = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $r = array_change_key_case((array) $row);
            $hint = ['kind' => $kind, 'table' => (string) ($r['tbl'] ?? ''), 'index' => (string) ($r['idx'] ?? '')];
            if ($kind === 'unused') {
                $hint['since'] = (string) ($r['since'] ?? $fallbackSince ?? '');
            }
            $out[] = $hint;
        }

        return $out;
    }
}
