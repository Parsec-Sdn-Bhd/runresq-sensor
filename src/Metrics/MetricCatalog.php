<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

/**
 * The CLOSED list of metrics the sensor may send (sensor contract v4). A name outside it is refused by the schema, so a
 * collector cannot grow the payload by accident. Each metric belongs to one monitor type the hub files it under, and to a
 * scope family: `host` metrics say host|container, `db` metrics say co_located|remote.
 */
final class MetricCatalog
{
    public const HOST_SCOPES = ['host', 'container'];

    public const DB_SCOPES = ['co_located', 'remote'];

    /** @var array<string, array{type: string, scopes: list<string>}> */
    public const METRICS = [
        'queue.depth' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'queue.oldest_job_age_seconds' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'queue.failed_jobs' => ['type' => 'queue', 'scopes' => self::HOST_SCOPES],
        'worker.heartbeat_age_seconds' => ['type' => 'workers', 'scopes' => self::HOST_SCOPES],
        'scheduler.tick' => ['type' => 'scheduler', 'scopes' => self::HOST_SCOPES],
        'cache.reachable' => ['type' => 'cache', 'scopes' => self::HOST_SCOPES],
        'cache.latency_ms' => ['type' => 'cache', 'scopes' => self::HOST_SCOPES],
        'errors.per_minute' => ['type' => 'error_rate', 'scopes' => self::HOST_SCOPES],
        'load.1m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'load.5m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'load.15m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'memory.used_bytes' => ['type' => 'memory', 'scopes' => self::HOST_SCOPES],
        'memory.total_bytes' => ['type' => 'memory', 'scopes' => self::HOST_SCOPES],
        'disk.used_bytes' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'disk.free_bytes' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        // Host agent additions. The SCHEMA widens only: no sensor collector sends these (the host agent does, over the host route).
        'cpu.used_percent' => ['type' => 'cpu_usage', 'scopes' => self::HOST_SCOPES],
        'cpu.iowait_percent' => ['type' => 'cpu_usage', 'scopes' => self::HOST_SCOPES],
        'swap.used_percent' => ['type' => 'swap', 'scopes' => self::HOST_SCOPES],
        'load.per_core_1m' => ['type' => 'cpu_load', 'scopes' => self::HOST_SCOPES],
        'filesystem.used_percent' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'filesystem.inodes_used_percent' => ['type' => 'disk', 'scopes' => self::HOST_SCOPES],
        'disk.read_bytes_per_s' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'disk.write_bytes_per_s' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'disk.busy_percent' => ['type' => 'disk_io', 'scopes' => self::HOST_SCOPES],
        'network.in_bytes_per_s' => ['type' => 'network', 'scopes' => self::HOST_SCOPES],
        'network.out_bytes_per_s' => ['type' => 'network', 'scopes' => self::HOST_SCOPES],
        // Host agent monitoring slices 2 to 4 (2026-12-18), host agent only: CPU steal, OOM kills in the interval, TCP retransmitted segments as a percentage of segments sent, days to a declared certificate's expiry
        // (subject: its CN in template form), and a declared PHP-FPM pool's summary (subject: the pool name).
        'cpu.steal_percent' => ['type' => 'cpu_usage', 'scopes' => self::HOST_SCOPES],
        'memory.oom_kills' => ['type' => 'memory', 'scopes' => self::HOST_SCOPES],
        'container.running' => ['type' => 'container_health', 'scopes' => self::HOST_SCOPES], // features plan part 7: host agent only
        'container.near_memory_limit' => ['type' => 'container_health', 'scopes' => self::HOST_SCOPES],
        'web.requests_per_min' => ['type' => 'web_server', 'scopes' => self::HOST_SCOPES], // features plan part 8: host agent only, opt-in
        'web.errors_5xx_per_min' => ['type' => 'web_server', 'scopes' => self::HOST_SCOPES],
        'web.error_share_percent' => ['type' => 'web_server', 'scopes' => self::HOST_SCOPES],
        'web.log_partly_read' => ['type' => 'web_server', 'scopes' => self::HOST_SCOPES], // 1 while a pass had to skip part of a log (too much to read), shown only
        'web.error_lines_per_min' => ['type' => 'web_server', 'scopes' => self::HOST_SCOPES],
        'ssh.failed_logins' => ['type' => 'ssh_logins', 'scopes' => self::HOST_SCOPES], // features plan part 6: host agent only, opt-in
        'network.tcp_retransmit_percent' => ['type' => 'network', 'scopes' => self::HOST_SCOPES],
        'certificate.days_remaining' => ['type' => 'certificate', 'scopes' => self::HOST_SCOPES],
        'php_fpm.active_processes' => ['type' => 'php_fpm', 'scopes' => self::HOST_SCOPES],
        'php_fpm.idle_processes' => ['type' => 'php_fpm', 'scopes' => self::HOST_SCOPES],
        'php_fpm.total_processes' => ['type' => 'php_fpm', 'scopes' => self::HOST_SCOPES],
        'php_fpm.listen_queue' => ['type' => 'php_fpm', 'scopes' => self::HOST_SCOPES],
        'php_fpm.max_children_reached' => ['type' => 'php_fpm', 'scopes' => self::HOST_SCOPES],
        'db.ping_ms' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.connections' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.size_bytes' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        // Step 2 database stats (hub first): the server's connection limit, active statements past 30 s, sessions waiting on a lock. Each is in GATED too. `db.locks_waiting` is not one thing across engines:
        // on Postgres it counts sessions waiting on a HEAVYWEIGHT lock (`wait_event_type = 'Lock'`: table, row, transaction id, advisory; not LWLocks), on MySQL and MariaDB InnoDB ROW-lock waits only (no metadata locks).
        'db.connections_max' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.long_queries' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.locks_waiting' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        // Features plan part 2: running totals the hub turns into the last hour (a total that falls is a restart), and a replica's lag and whether it stopped (subject: `replica-1`, `replica-2`, in the order of the app's read hosts). Gated.
        'db.deadlocks_total' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.cache_hits_total' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.cache_reads_total' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.replica_lag_seconds' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.replica_stopped' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        // Step 7 B3, the server agent's database helper only (no sensor collector sends them): whether the database answers (1 or 0), and the size of its table files (MySQL and MariaDB).
        'db.answers' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.table_files_bytes' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        // Step 7 E15, the server agent's helper on Redis and Valkey only.
        'db.memory_used_bytes' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.memory_limit_bytes' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.evicts_when_full' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.evicted_keys_total' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.blocked_clients' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.save_failed' => ['type' => 'db_health', 'scopes' => self::DB_SCOPES],
        'db.last_save_age_seconds' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        'db.replica_last_contact_seconds' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
        // Said only after a successful read, so the hub can tell "gone for a good reason" from "not read": the server is no replica.
        'db.replica_none' => ['type' => 'db_extra', 'scopes' => self::DB_SCOPES],
    ];

    /**
     * Metrics a hub older than them refuses (its catalog is closed, and one unknown name refuses the WHOLE batch). {@see MetricDrain} sends them only while the hub has not refused them: on a refusal of a batch carrying
     * one it remembers the refusal for an hour ({@see RequestsSupport}) and resends the batch without them, so an older hub never costs the other samples. While it remembers, the collector does not run their reads at all.
     */
    public const GATED = [...self::GATED_GROUPS['db_stats'], ...self::GATED_GROUPS['db_extra_stats']];

    /**
     * {@see self::GATED} in named groups, oldest first, each with its own refusal memory in {@see MetricDrain}: a hub that does not know a newer group still takes the older ones. A new gated metric goes in a new group, never in an old one.
     */
    public const GATED_GROUPS = [
        'db_stats' => ['db.connections_max', 'db.long_queries', 'db.locks_waiting'],
        'db_extra_stats' => ['db.deadlocks_total', 'db.cache_hits_total', 'db.cache_reads_total', 'db.replica_lag_seconds', 'db.replica_stopped'],
    ];

    public static function has(string $metric): bool
    {
        return isset(self::METRICS[$metric]);
    }
}
