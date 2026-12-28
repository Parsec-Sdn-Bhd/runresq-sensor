<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use RunResq\Sensor\Metrics\Collector;
use Throwable;

/**
 * Replication state of each read host of the default connection (`read.host`), subjects `replica-1`, `replica-2` in config order. Each host gets its own connection from a COPY of the config (2 s to connect,
 * never the host's own connection, closed at once), is read after every other collector, and fails alone. The host name never leaves. A read host that is really the primary says nothing.
 */
final class ReplicaCollector implements Collector
{
    public const CONNECT_SECONDS = 2;

    /**
     * @param  (Closure(): bool)|null  $gated  whether the `db_extra_stats` group may be sent
     * @param  (Closure(string, int): Connection)|null  $connect  a connection for read host n (tests); null = from the config copy
     */
    public function __construct(private readonly ?Closure $gated, private readonly Repository $config, private readonly ?string $state = null, private readonly ?Closure $connect = null, private readonly ?Closure $clock = null) {}

    public function collect(): array
    {
        if ($this->gated === null || ! ($this->gated)()) {
            return [];
        }
        $out = [];
        foreach ($this->hosts() as $i => $host) {
            $name = 'replica-'.($i + 1);
            try {
                $db = $this->connect === null ? $this->open($i, $host) : ($this->connect)($name, $i);
                try {
                    foreach (DatabaseStatistics::replica($db, $db->getDriverName(), $name, $this->state, $this->clock === null ? time() : ($this->clock)(), $this->memoryKey($host)) as $metric => $value) {
                        $out[] = [$metric, $name, $value];
                    }
                } finally {
                    if ($this->connect === null) {
                        DB::purge('runresq_replica_'.$i);
                    }
                }
            } catch (Throwable) {
                // an unreachable host costs only its own readings
            }
        }

        return $out;
    }

    /** Which host this is for the kept memory: a hash of its host and port (never its position in the list), so reordering the hosts moves nothing. Stays in the app's own storage. */
    private function memoryKey(string $host): string
    {
        $default = (string) $this->config->get('database.default');
        $port = $this->config->get("database.connections.$default.read.port") ?? $this->config->get("database.connections.$default.port");

        return substr(hash('sha256', strtolower($host).':'.(is_scalar($port) ? (string) $port : '')), 0, 16);
    }

    /** @return list<string> */
    private function hosts(): array
    {
        $default = (string) $this->config->get('database.default');
        $hosts = $this->config->get("database.connections.$default.read.host");
        $driver = $this->config->get("database.connections.$default.driver");
        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', is_array($hosts) ? $hosts : ($hosts === null ? [] : [$hosts])), fn (string $h): bool => $h !== ''));
    }

    private function open(int $i, string $host): Connection
    {
        $default = (string) $this->config->get('database.default');
        /** @var array<string, mixed> $settings */
        $settings = (array) $this->config->get("database.connections.$default");
        $read = (array) ($settings['read'] ?? []);
        unset($settings['read'], $settings['write'], $settings['sticky'], $read['host']);
        $settings = [...$settings, ...$read, 'host' => $host];
        $settings['options'] = [PDO::ATTR_TIMEOUT => self::CONNECT_SECONDS] + (array) ($settings['options'] ?? []);
        $private = 'runresq_replica_'.$i;
        DB::purge($private);
        DB::connectUsing($private, $settings, true);

        return DB::connection($private);
    }
}
