<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use RunResq\Sensor\Facts\FactsSchema;

/**
 * The metrics body, as a pure function: what is wrong with it, or nothing. Closed on every level: an unknown key refuses the whole
 * batch, `subject` and `instance` are identifiers only (no free text, so no personal data can ride in a name), and a value is a
 * finite number (a string, an array, INF and NaN are refused). The hub's ingest reuses this class, so the two sides cannot drift.
 */
final class MetricBatchSchema
{
    public const MAX_SAMPLES = 200;

    /** request-rollup entries per batch, buckets per entry and the largest count one entry may carry. */
    public const MAX_REQUESTS = 200;

    public const MAX_BUCKETS = 32;

    public const MAX_COUNT = 1_000_000_000;

    public const IDENTIFIER = '/^[A-Za-z0-9._:\/-]{1,64}$/D';

    /** The optional `release` block: the release label the host runs (RUNRESQ_RELEASE) and its 40-hex commit or null (RUNRESQ_RELEASE_COMMIT). */
    public const RELEASE_VERSION_MAX = 120;

    public const COMMIT = '/^[0-9a-f]{40}$/D';

    /** A control character as the hub's database sees one (`[[:cntrl:]]`: C0, DEL and the C1 range U+0080 to U+009F), so a value this schema takes is never refused by a CHECK. */
    private const CONTROL = '/[\x00-\x1F\x7F\x{80}-\x{9F}]/u';

    /** The optional `environment`: the app's environment name as its error events carry it (RUNRESQ_ENVIRONMENT, else APP_ENV), at most this many characters, no control character, not blank. */
    public const ENVIRONMENT_MAX = 40;

    /**
     * The step 2 keys an older hub's closed schema refuses (`release`, `environment`, and `hostname`, the server's host name sent only when no `instance` is: it names the hub's server row and never a monitor key).
     * {@see MetricDrain} resends a refused batch without them.
     */
    public const IDENTITY_KEYS = ['release', 'environment', 'hostname'];

    /** The optional `business` block (features plan part 1): at most this many declared names per app, the longest name and the longest period or beat interval (30 days, in minutes). */
    public const MAX_BUSINESS = 50;

    public const BUSINESS_NAME_MAX = 40;

    public const BUSINESS_MAX_MINUTES = 43200;

    /** The optional `checks` block (features plan part 4, data checks): at most this many declared checks per app, and the longest interval (30 days, in minutes). */
    public const MAX_CHECKS = 20;

    /** The largest count a check may report (a bigint on the hub). */
    public const MAX_COUNT_CHECK = 9_000_000_000_000_000;

    public const CHECK_OUTCOMES = ['ok', 'failed', 'timed_out'];

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/D';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const MAX_VALUE = 1.0e15;

    /** @param  array<string, mixed>  $batch  @return list<string> */
    public static function errors(array $batch): array
    {
        $errors = [];
        self::closed($batch, ['sensor_version', 'contract_version', 'payload_type', 'batch_id', 'instance', 'sampled_at', 'samples', 'dropped', 'requests', 'release', 'environment', 'hostname', 'runtime', 'business', 'checks', 'scheduled'], 'batch', $errors);
        if (($batch['payload_type'] ?? null) !== 'metrics') {
            $errors[] = 'payload_type must be metrics';
        }
        if (($batch['contract_version'] ?? null) !== 4) {
            $errors[] = 'contract_version must be 4';
        }
        if (! is_string($batch['sensor_version'] ?? null) || $batch['sensor_version'] === '' || strlen($batch['sensor_version']) > 32) {
            $errors[] = 'sensor_version invalid';
        }
        if (! is_string($batch['batch_id'] ?? null) || preg_match(self::UUID, $batch['batch_id']) !== 1) {
            $errors[] = 'batch_id must be a uuid v4';
        }
        if (array_key_exists('instance', $batch) && ! self::identifier($batch['instance'])) {
            $errors[] = 'instance must be an identifier';
        }
        if (! self::time($batch['sampled_at'] ?? null)) {
            $errors[] = 'sampled_at must be RFC3339 UTC';
        }
        if (array_key_exists('release', $batch)) {
            self::release($batch['release'], $errors);
        }
        if (array_key_exists('environment', $batch) && ! self::environment($batch['environment'])) {
            $errors[] = 'environment must be a name of 1 to 40 characters';
        }
        if (array_key_exists('hostname', $batch) && ! self::identifier($batch['hostname'])) {
            $errors[] = 'hostname must be an identifier';
        }
        // `scheduled` marks the batch of a cron run (step 7 A8). Only ever true: a batch that is not one leaves it out. The Laravel sensor never sends it.
        if (array_key_exists('scheduled', $batch) && $batch['scheduled'] !== true) {
            $errors[] = 'scheduled must be true';
        }
        $samples = $batch['samples'] ?? null;
        // `samples` may be empty ONLY when the batch carries `requests`, or is a check-in (`scheduled`: the Node sensor has no readings of the server). Without either the 1-200 rule is unchanged.
        $min = array_key_exists('requests', $batch) || ($batch['scheduled'] ?? null) === true ? 0 : 1;
        if (! is_array($samples) || ! array_is_list($samples) || count($samples) < $min || count($samples) > self::MAX_SAMPLES) {
            $errors[] = 'samples must be a list of '.$min.'-'.self::MAX_SAMPLES;
            $samples = [];
        }
        if (array_key_exists('requests', $batch)) {
            self::requests($batch['requests'], $errors);
        }
        if (array_key_exists('business', $batch)) {
            self::business($batch['business'], $errors);
        }
        if (array_key_exists('checks', $batch)) {
            self::checks($batch['checks'], $errors);
        }
        foreach ($samples as $i => $sample) {
            if (! is_array($sample)) {
                $errors[] = "samples.$i must be an object";

                continue;
            }
            self::sample($sample, "samples.$i", $errors);
        }
        if (array_key_exists('dropped', $batch)) {
            $d = $batch['dropped'];
            if (! is_array($d)) {
                $errors[] = 'dropped must be an object';
            } else {
                self::closed($d, ['count', 'window_start', 'window_end'], 'dropped', $errors);
                if (! is_int($d['count'] ?? null) || $d['count'] < 0) {
                    $errors[] = 'dropped.count must be a non-negative integer';
                }
                if (! self::time($d['window_start'] ?? null) || ! self::time($d['window_end'] ?? null)) {
                    $errors[] = 'dropped window must be RFC3339 UTC';
                }
            }
        }

        return $errors;
    }

    /**
     * A declared business name: letters, digits and `_ : -`, dot-separated parts, starting with a letter, at most 40 characters, and no part that is only digits, a UUID or a long hex run (`orders.12345` must not slip an
     * id in as a name).
     */
    public static function businessName(mixed $name): bool
    {
        if (! is_string($name) || strlen($name) > self::BUSINESS_NAME_MAX || preg_match('/^[A-Za-z][A-Za-z0-9_:-]*(\.[A-Za-z0-9_:-]+)*$/D', $name) !== 1) {
            return false;
        }
        foreach (explode('.', $name) as $part) {
            if (preg_match('/^[0-9]+$/D', $part) === 1 || preg_match('/^[0-9a-fA-F]{12,}$/D', $part) === 1 || preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-/D', $part) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The `business` block: `heartbeats` (name, every_minutes, last_beat_at or null) and `counts` (name, per_minutes, at_least or null, amount since the last batch), both lists present (an empty block says nothing is
     * declared, so a removal is seen), at most {@see self::MAX_BUSINESS} names in all, each name once.
     *
     * @param  array<mixed>  $errors
     */
    private static function business(mixed $business, array &$errors): void
    {
        if (! is_array($business) || array_is_list($business) && $business !== []) {
            $errors[] = 'business must be an object';

            return;
        }
        self::closed($business, ['heartbeats', 'counts'], 'business', $errors);
        $names = [];
        foreach (['heartbeats' => ['name', 'every_minutes', 'last_beat_at'], 'counts' => ['name', 'per_minutes', 'at_least', 'amount']] as $list => $keys) {
            $rows = $business[$list] ?? null;
            if (! is_array($rows) || ! array_is_list($rows)) {
                $errors[] = "business.$list must be a list";

                continue;
            }
            foreach ($rows as $i => $row) {
                $where = "business.$list.$i";
                if (! is_array($row)) {
                    $errors[] = "$where must be an object";

                    continue;
                }
                self::closed($row, $keys, $where, $errors);
                if (! self::businessName($row['name'] ?? null)) {
                    $errors[] = "$where.name invalid";
                } elseif (isset($names[$row['name']])) {
                    $errors[] = "$where.name repeated";
                } else {
                    $names[$row['name']] = true;
                }
                $minutes = $list === 'heartbeats' ? 'every_minutes' : 'per_minutes';
                if (! is_int($row[$minutes] ?? null) || $row[$minutes] < 1 || $row[$minutes] > self::BUSINESS_MAX_MINUTES) {
                    $errors[] = "$where.$minutes must be 1-".self::BUSINESS_MAX_MINUTES;
                }
                if ($list === 'heartbeats' && array_key_exists('last_beat_at', $row) && $row['last_beat_at'] !== null && ! self::time($row['last_beat_at'])) {
                    $errors[] = "$where.last_beat_at must be RFC3339 UTC or null";
                }
                if ($list === 'counts') {
                    if (array_key_exists('at_least', $row) && $row['at_least'] !== null && (! is_int($row['at_least']) || $row['at_least'] < 1 || $row['at_least'] > self::MAX_COUNT)) {
                        $errors[] = "$where.at_least must be a positive integer or null";
                    }
                    if (! is_int($row['amount'] ?? null) || $row['amount'] < 0 || $row['amount'] > self::MAX_COUNT) {
                        $errors[] = "$where.amount must be a non-negative integer";
                    }
                }
            }
        }
        if (count($names) > self::MAX_BUSINESS || count((array) ($business['heartbeats'] ?? [])) + count((array) ($business['counts'] ?? [])) > self::MAX_BUSINESS) {
            $errors[] = 'business holds at most '.self::MAX_BUSINESS.' names';
        }
    }

    /**
     * The `checks` block: a list (EMPTY when no check is declared, so a removal is seen) of at most {@see self::MAX_CHECKS} declared checks, each name once: `name` (the business name rule), `every_minutes`, and, for a check
     * that ran since the batch before, `outcome` (ok, failed, timed_out), `ran_at`, `duration_ms` and, only when it finished (ok), `count`. A check that did not run carries none of the four. No row ids, no text.
     *
     * @param  array<mixed>  $errors
     */
    private static function checks(mixed $checks, array &$errors): void
    {
        if (! is_array($checks) || ! array_is_list($checks)) {
            $errors[] = 'checks must be a list';

            return;
        }
        if (count($checks) > self::MAX_CHECKS) {
            $errors[] = 'checks holds at most '.self::MAX_CHECKS.' checks';
        }
        $names = [];
        foreach ($checks as $i => $row) {
            $where = "checks.$i";
            if (! is_array($row)) {
                $errors[] = "$where must be an object";

                continue;
            }
            self::closed($row, ['name', 'every_minutes', 'outcome', 'ran_at', 'duration_ms', 'count'], $where, $errors);
            if (! self::businessName($row['name'] ?? null)) {
                $errors[] = "$where.name invalid";
            } elseif (isset($names[$row['name']])) {
                $errors[] = "$where.name repeated";
            } else {
                $names[$row['name']] = true;
            }
            if (! is_int($row['every_minutes'] ?? null) || $row['every_minutes'] < 1 || $row['every_minutes'] > self::BUSINESS_MAX_MINUTES) {
                $errors[] = "$where.every_minutes must be 1-".self::BUSINESS_MAX_MINUTES;
            }
            $ran = array_key_exists('outcome', $row) || array_key_exists('ran_at', $row) || array_key_exists('duration_ms', $row);
            if ($ran) {
                if (! in_array($row['outcome'] ?? null, self::CHECK_OUTCOMES, true)) {
                    $errors[] = "$where.outcome must be one of ".implode(', ', self::CHECK_OUTCOMES);
                }
                if (! self::time($row['ran_at'] ?? null)) {
                    $errors[] = "$where.ran_at must be RFC3339 UTC";
                }
                if (! is_int($row['duration_ms'] ?? null) || $row['duration_ms'] < 0 || $row['duration_ms'] > 86_400_000) {
                    $errors[] = "$where.duration_ms must be 0-86400000";
                }
            }
            if (array_key_exists('count', $row) && (($row['outcome'] ?? null) !== 'ok' || ! is_int($row['count']) || $row['count'] < 0 || $row['count'] > self::MAX_COUNT_CHECK)) {
                $errors[] = "$where.count must be a non-negative integer, sent only with outcome ok";
            }
        }
    }

    /**
     * the request-path rollup entries, SHAPE only (the hub judges a key and the bucket count against its own rules and refuses an entry alone, never the batch). The route and host are bounded
     * strings; the window is on a 5-minute boundary; a count is a non-negative integer.
     *
     * @param  array<mixed>  $errors
     */
    private static function requests(mixed $requests, array &$errors): void
    {
        if (! is_array($requests) || ! array_is_list($requests) || $requests === [] || count($requests) > self::MAX_REQUESTS) {
            $errors[] = 'requests must be a list of 1-'.self::MAX_REQUESTS;

            return;
        }
        foreach ($requests as $i => $r) {
            if (! is_array($r)) {
                $errors[] = "requests.$i must be an object";

                continue;
            }
            self::closed($r, ['route', 'host', 'status_class', 'window_start', 'bucket_version', 'counts'], "requests.$i", $errors);
            if (! is_string($r['route'] ?? null) || $r['route'] === '' || strlen($r['route']) > 160) {
                $errors[] = "requests.$i.route invalid";
            }
            if (array_key_exists('host', $r) && (! is_string($r['host']) || $r['host'] === '' || strlen($r['host']) > 120)) {
                $errors[] = "requests.$i.host invalid";
            }
            if (! is_string($r['status_class'] ?? null) || strlen($r['status_class']) > 8) {
                $errors[] = "requests.$i.status_class invalid";
            }
            $start = $r['window_start'] ?? null;
            if (! self::time($start) || strtotime($start) === false || strtotime($start) % 300 !== 0 || str_contains($start, '.')) {
                $errors[] = "requests.$i.window_start must be a 5-minute boundary";
            }
            if (! is_int($r['bucket_version'] ?? null) || $r['bucket_version'] < 1) {
                $errors[] = "requests.$i.bucket_version invalid";
            }
            $counts = $r['counts'] ?? null;
            if (! is_array($counts) || ! array_is_list($counts) || $counts === [] || count($counts) > self::MAX_BUCKETS) {
                $errors[] = "requests.$i.counts must be a list of 1-".self::MAX_BUCKETS;
            } else {
                foreach ($counts as $n) {
                    if (! is_int($n) || $n < 0 || $n > self::MAX_COUNT) {
                        $errors[] = "requests.$i.counts must be non-negative integers";

                        break;
                    }
                }
            }
        }
    }

    /**
     * `release`: closed, `version` a non-empty string of at most {@see self::RELEASE_VERSION_MAX} characters with no control character, `commit` 40 lowercase hex or null. Optional: a sensor before it sends none.
     *
     * @param  array<mixed>  $errors
     */
    private static function release(mixed $release, array &$errors): void
    {
        if (! is_array($release) || array_is_list($release)) {
            $errors[] = 'release must be an object';

            return;
        }
        self::closed($release, ['version', 'commit'], 'release', $errors);
        $version = $release['version'] ?? null;
        if (! is_string($version) || $version === '' || strlen($version) > self::RELEASE_VERSION_MAX || self::hasControl($version)) {
            $errors[] = 'release.version invalid';
        }
        if (! array_key_exists('commit', $release) || ($release['commit'] !== null && (! is_string($release['commit']) || preg_match(self::COMMIT, $release['commit']) !== 1))) {
            $errors[] = 'release.commit must be 40 lowercase hex or null';
        }
    }

    /** @param  array<string, mixed>  $sample  @param  list<string>  $errors */
    private static function sample(array $sample, string $at, array &$errors): void
    {
        self::closed($sample, ['metric', 'subject', 'scope', 'value', 'sampled_at'], $at, $errors);
        $metric = $sample['metric'] ?? null;
        if (! is_string($metric) || ! MetricCatalog::has($metric)) {
            $errors[] = "$at.metric is not in the catalog";
        } elseif (! in_array($sample['scope'] ?? null, MetricCatalog::METRICS[$metric]['scopes'], true)) {
            $errors[] = "$at.scope invalid for $metric";
        }
        if (array_key_exists('subject', $sample) && ! self::identifier($sample['subject'])) {
            $errors[] = "$at.subject must be an identifier";
        }
        $v = $sample['value'] ?? null;
        if ((! is_int($v) && ! is_float($v)) || ! is_finite((float) $v) || abs((float) $v) > self::MAX_VALUE) {
            $errors[] = "$at.value must be a finite number";
        }
        if (! self::time($sample['sampled_at'] ?? null)) {
            $errors[] = "$at.sampled_at must be RFC3339 UTC";
        }
    }

    /** @param  array<mixed>  $body  @param  list<string>  $allowed  @param  list<string>  $errors */
    private static function closed(array $body, array $allowed, string $at, array &$errors): void
    {
        foreach (array_keys($body) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors[] = "$at has an unknown key";
            }
        }
    }

    private static function identifier(mixed $v): bool
    {
        return is_string($v) && preg_match(self::IDENTIFIER, $v) === 1;
    }

    private static function time(mixed $v): bool
    {
        return is_string($v) && preg_match(self::TIME, $v) === 1
            && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) && (int) substr($v, 11, 2) < 24 && (int) substr($v, 14, 2) < 60 && (int) substr($v, 17, 2) < 60;
    }

    /**
     * The optional `runtime {php, db_driver}` (part 4, G9) NEVER refuses a batch: the readings matter more than the label. What the hub keeps of it is each half that is readable, the rest dropped: `php` a version
     * string of at most 64 allowed characters, `db_driver` one of {@see FactsSchema::DB_DRIVERS}; anything else (an engine the list does not hold, a custom driver, an odd version, an unknown key, a block that is not an object) is null.
     *
     * @return array{php: ?string, db_driver: ?string}
     */
    public static function runtimeOf(mixed $runtime): array
    {
        $php = is_array($runtime) ? ($runtime['php'] ?? null) : null;
        $driver = is_array($runtime) ? ($runtime['db_driver'] ?? null) : null;

        return [
            'php' => is_string($php) && preg_match('/^[A-Za-z0-9._+~-]{1,64}$/D', $php) === 1 ? $php : null,
            'db_driver' => is_string($driver) && in_array($driver, FactsSchema::DB_DRIVERS, true) ? $driver : null,
        ];
    }

    public static function environment(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::ENVIRONMENT_MAX && ! self::hasControl($name);
    }

    /** True for a control character, and for a string that is not valid UTF-8 (the pattern cannot read it). */
    public static function hasControl(string $value): bool
    {
        return preg_match(self::CONTROL, $value) !== 0;
    }
}
