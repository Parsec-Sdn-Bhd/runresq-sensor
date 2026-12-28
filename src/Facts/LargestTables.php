<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Illuminate\Support\Facades\DB;
use RunResq\Sensor\Metrics\Collectors\DatabaseCollector;
use Throwable;

/**
 * The largest tables of the host's default connection (data and indexes), for the daily facts document's `db_tables`. One read-only statement capped at {@see self::TIMEOUT_MS} by the server; pgsql and mysql only.
 * A name outside {@see FactsSchema::TABLE_NAME} is left out, and any failure is no list (null), never an error into the host. Postgres names a table outside `public` as `schema.table` and leaves out the catalog, TOAST and temporary schemas (`pg_temp_*`, `pg_toast_temp_*`).
 */
final class LargestTables
{
    public const TIMEOUT_MS = 2000;

    /** The default connection's driver name when it is one {@see FactsSchema::DB_DRIVERS} names, else null; the name only, never the connection's settings. Never throws. */
    public static function driver(): ?string
    {
        try {
            $driver = DB::connection()->getDriverName();
        } catch (Throwable) {
            return null;
        }

        return in_array($driver, FactsSchema::DB_DRIVERS, true) ? $driver : null;
    }

    /** @return list<array{name: string, bytes: int}>|null */
    public static function list(): ?array
    {
        try {
            $db = DB::connection();
            $driver = $db->getDriverName();
            $limit = FactsSchema::MAX_TABLES;
            if ($driver === 'pgsql') {
                $rows = DatabaseCollector::capped($db, self::TIMEOUT_MS, fn (): array => $db->select("select case when n.nspname = 'public' then c.relname else n.nspname || '.' || c.relname end as name, pg_total_relation_size(c.oid) as bytes
                    from pg_class c join pg_namespace n on n.oid = c.relnamespace
                    where c.relkind in ('r', 'm') and n.nspname not in ('pg_catalog', 'information_schema') and n.nspname not like 'pg\\_toast%' and n.nspname not like 'pg\\_temp\\_%'
                    order by pg_total_relation_size(c.oid) desc limit {$limit}"));
            } elseif ($driver === 'mysql' || $driver === 'mariadb') {
                $select = "table_name as name, coalesce(data_length, 0) + coalesce(index_length, 0) as bytes from information_schema.tables
                    where table_schema = database() and table_type = 'BASE TABLE' order by bytes desc limit {$limit}";
                $rows = $db->select(DatabaseCollector::cappedSelect($db, $select, self::TIMEOUT_MS));
            } else {
                return null;
            }
            $out = [];
            foreach ($rows as $row) {
                $r = array_change_key_case((array) $row);
                $table = ['name' => $r['name'] ?? null, 'bytes' => is_numeric($r['bytes'] ?? null) ? (int) $r['bytes'] : null];
                if (FactsSchema::tableRow($table)) {
                    /** @var array{name: string, bytes: int} $table */
                    $out[] = $table;
                }
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }
}
