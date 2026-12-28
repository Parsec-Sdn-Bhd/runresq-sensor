<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use PDO;
use RunResq\Sensor\Metrics\Collectors\DatabaseCollector;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * The extra database connections the install names (`RUNRESQ_METRICS_DB_CONNECTIONS`, at most {@see self::MAX}), read the way the default one is, under the connection's name as the subject. They are read AFTER the
 * main batch is saved, in a batch of their own, and each in a CHILD PROCESS that is stopped after {@see ProcessReader::SECONDS} seconds: a server that accepts a connection and never answers cannot be bounded from inside
 * PHP. A connection is marked to be skipped for {@see self::SKIP_SECONDS} BEFORE its read starts and the mark is cleared when the read succeeds, so a read that was killed, or a run that crashed, also costs one try in ten
 * minutes and not one a minute. The same database under two names (same driver, host, port and database, the default connection included) is read once. Each connection is opened under a private name, so the
 * host's own connection of that name is never touched. Where no child process can be started nothing extra is read ({@see self::available()}).
 */
final class ExtraDatabases
{
    public const MAX = 5;

    public const CONNECT_SECONDS = 2;

    public const SKIP_SECONDS = 600;

    /**
     * @param  list<string>  $names  connection names from the host's `database.connections`
     * @param  Closure(string): ?array<mixed>  $runner  reads one connection by name in its own process and returns what it printed
     * @param  (Closure(): int)|null  $clock  unix seconds
     */
    public function __construct(private readonly array $names, private readonly string $statePath, private readonly Closure $runner, private readonly ?Closure $clock = null) {}

    /** The program that reads one connection: this app's own console, run by the same PHP. @return list<string> */
    public static function command(string $basePath): array
    {
        return [(string) (new PhpExecutableFinder)->find(), $basePath.'/artisan', 'runresq-sensor:db-read'];
    }

    /** Whether extra connections can be read here at all: a child process must be possible (not on Windows, where the child cannot end itself). */
    public static function available(string $basePath): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && ProcessReader::available() && is_file($basePath.'/artisan') && (new PhpExecutableFinder)->find() !== false;
    }

    /**
     * The usable names out of the setting: identifiers the host has a connection for, no repeats, at most {@see self::MAX}, and none that is the same database as the default connection or as one before it.
     *
     * @param  string|list<string>|null  $raw
     * @return list<string>
     */
    public static function names(string|array|null $raw, Repository $config): array
    {
        try {
            return self::resolveNames($raw, $config);
        } catch (Throwable) {
            return []; // never into the sampler
        }
    }

    /** @param  string|list<string>|null  $raw @return list<string> */
    private static function resolveNames(string|array|null $raw, Repository $config): array
    {
        $entries = is_array($raw) ? $raw : explode(',', (string) $raw);
        $names = [];
        $seen = [];
        $default = (string) $config->get('database.default');
        if (is_array($config->get("database.connections.$default"))) {
            $seen[self::identity(self::settings($config, $default))] = true;
        }
        foreach ($entries as $entry) {
            $name = trim((string) $entry);
            if ($name === '' || preg_match(MetricBatchSchema::IDENTIFIER, $name) !== 1 || ! is_array($config->get("database.connections.$name")) || in_array($name, $names, true) || count($names) >= self::MAX) {
                continue;
            }
            $identity = self::identity(self::settings($config, $name));
            if (isset($seen[$identity])) {
                continue;
            }
            $seen[$identity] = true;
            $names[] = $name;
        }

        return $names;
    }

    /** The connection's settings as Laravel resolves them: a `url` wins over the `host`, `port` and `database` beside it. @return array<string, mixed> */
    public static function settings(Repository $config, string $name): array
    {
        return (new ConfigurationUrlParser)->parseConfiguration((array) $config->get("database.connections.$name"));
    }

    /**
     * Which database a connection reaches: driver, port, database and every host it names (`host`, `read.host`, `write.host`, each a string or a list), sorted. Nothing is cast: a setting of any shape yields a key.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function identity(array $settings): string
    {
        $hosts = [];
        foreach ([$settings['host'] ?? null, $settings['read']['host'] ?? null, $settings['write']['host'] ?? null] as $host) {
            foreach (is_array($host) ? $host : [$host] as $one) {
                $hosts[] = is_scalar($one) ? strtolower((string) $one) : '';
            }
        }
        sort($hosts);
        $scalar = fn (string $key): string => is_scalar($settings[$key] ?? null) ? strtolower((string) $settings[$key]) : '';

        return implode('|', [$scalar('driver'), implode(',', array_unique($hosts)), $scalar('port'), $scalar('database')]);
    }

    public function any(): bool
    {
        return $this->names !== [];
    }

    /**
     * @return list<array{0: string, 1: string, 2: int|float, 3: string}> metric, subject (the connection's name), value and scope
     */
    public function collect(): array
    {
        $now = $this->clock === null ? time() : ($this->clock)();
        $skipped = $this->skipped();
        $out = [];
        foreach ($this->names as $name) {
            if (($skipped[$name] ?? 0) > $now) {
                continue;
            }
            // Marked BEFORE the read: a read that is killed, or a run that dies, leaves the mark.
            $skipped[$name] = $now + self::SKIP_SECONDS;
            $this->remember($skipped, $now);
            $rows = $this->rows(($this->runner)($name));
            if ($rows !== null) {
                $out = [...$out, ...array_map(fn (array $r): array => [$r[0], $name, $r[2], $r[3]], $rows)];
                unset($skipped[$name]);
                $this->remember($skipped, $now);
            }
        }

        return $out;
    }

    /**
     * What a connection's child printed, checked: a list of [metric, subject, value, scope] with the right types.
     *
     * @param  array<mixed>|null  $printed
     * @return list<array{0: string, 1: ?string, 2: int|float, 3: string}>|null
     */
    private function rows(?array $printed): ?array
    {
        $rows = $printed['rows'] ?? null;
        if (! is_array($rows) || $rows === []) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== 4 || ! is_string($row[0]) || ! (is_int($row[2]) || is_float($row[2])) || ! is_string($row[3])) {
                return null;
            }
            $out[] = [$row[0], null, $row[2], $row[3]];
        }

        return $out;
    }

    /**
     * The child's work: one connection opened under a private name, read, closed.
     *
     * @return list<array{0: string, 1: ?string, 2: int|float, 3: string}>
     */
    public static function readOne(Repository $config, string $name, bool $gated, string $sizeState): array
    {
        $settings = self::settings($config, $name);
        $host = $settings['host'] ?? null;
        $settings['options'] = [PDO::ATTR_TIMEOUT => self::CONNECT_SECONDS] + (array) ($settings['options'] ?? []);
        $private = 'runresq_extra_'.$name;
        DB::purge($private);
        DB::connectUsing($private, $settings, true);
        try {
            $scope = Scope::database(is_string($host) ? $host : null);

            return array_map(fn (array $r): array => [$r[0], $name, $r[2], $scope], DatabaseCollector::read(DB::connection($private), $name, $gated, $sizeState));
        } finally {
            DB::purge($private);
        }
    }

    /** @return array<string, int> */
    private function skipped(): array
    {
        $raw = is_file($this->statePath) ? @file_get_contents($this->statePath) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? array_map('intval', array_filter($decoded, 'is_numeric')) : [];
    }

    /** @param  array<string, int>  $skipped */
    private function remember(array $skipped, int $now): void
    {
        $live = array_filter($skipped, fn (int $until): bool => $until > $now);
        if ($live === [] && ! is_file($this->statePath)) {
            return;
        }
        $dir = dirname($this->statePath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $tmp = $this->statePath.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($live)) !== false) {
            @rename($tmp, $this->statePath);
        }
    }
}
