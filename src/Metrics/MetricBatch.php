<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use RunResq\Sensor\Sensor;

/** Builds the sensor contract v4 metrics body. A batch is minted once (its `batch_id` never changes) and resent unchanged. */
final class MetricBatch
{
    /**
     * @param  list<array{metric: string, subject?: string, scope: string, value: int|float, sampled_at: string}>  $samples
     * @param  array{count: int, window_start: string, window_end: string}|null  $dropped
     * @param  list<array<string, mixed>>|null  $requests  request-path rollup entries (the additive `requests` key)
     * @param  array<string, mixed>  $identity  the step 2 keys ({@see MetricBatchSchema::IDENTITY_KEYS}), each added when present: `release` ({@see self::release()}), `environment`, `hostname` (only when no `instance` is sent)
     * @param  array{heartbeats: list<array<string, mixed>>, counts: list<array<string, mixed>>}|null  $business  the `business` block (features plan part 1): left out when null
     * @param  list<array<string, mixed>>|null  $checks  the data checks block (the additive `checks` key: every declared check and the runs not yet sent; an empty list says none is declared)
     * @return array<string, mixed>
     */
    public static function build(array $samples, ?string $instance, ?array $dropped, string $sampledAt, ?array $requests = null, array $identity = [], ?array $business = null, ?array $checks = null): array
    {
        $batch = [
            'sensor_version' => Sensor::VERSION,
            'contract_version' => 4,
            'payload_type' => 'metrics',
            'batch_id' => self::uuid(),
        ];
        if ($instance !== null && preg_match(MetricBatchSchema::IDENTIFIER, $instance) === 1) {
            $batch['instance'] = $instance;
        }
        $batch['sampled_at'] = $sampledAt;
        $batch['samples'] = array_slice($samples, 0, MetricBatchSchema::MAX_SAMPLES);
        if ($dropped !== null && $dropped['count'] > 0) {
            $batch['dropped'] = $dropped;
        }
        if ($requests !== null) {
            $batch['requests'] = $requests;
        }
        if ($business !== null) {
            $batch['business'] = $business;
        }
        if ($checks !== null) {
            $batch['checks'] = $checks;
        }
        if (isset($identity['release'])) {
            $batch['release'] = $identity['release'];
        }
        if (isset($identity['environment']) && MetricBatchSchema::environment($identity['environment'])) {
            $batch['environment'] = $identity['environment'];
        }
        $runtime = isset($identity['runtime']) ? array_filter(MetricBatchSchema::runtimeOf($identity['runtime']), fn (?string $v): bool => $v !== null) : [];
        if ($runtime !== []) {
            $batch['runtime'] = $runtime; // the app's own PHP version and database driver name, so the hub's sandbox can run the same ones
        }
        if (! isset($batch['instance']) && isset($identity['hostname']) && is_string($identity['hostname']) && preg_match(MetricBatchSchema::IDENTIFIER, $identity['hostname']) === 1) {
            $batch['hostname'] = $identity['hostname'];
        }

        return $batch;
    }

    /**
     * The `release` block from the install's RUNRESQ_RELEASE and RUNRESQ_RELEASE_COMMIT: null (the key is omitted) when neither is usable. A version that is unset, empty, over the bound or holds a control character is
     * `unknown` (as the events say); a commit that is not 40 lowercase hex is null.
     *
     * @return array{version: string, commit: string|null}|null
     */
    public static function release(mixed $version, mixed $commit): ?array
    {
        $version = is_string($version) ? trim($version) : '';
        $version = $version !== '' && strlen($version) <= MetricBatchSchema::RELEASE_VERSION_MAX && ! MetricBatchSchema::hasControl($version) ? $version : null;
        $commit = is_string($commit) && preg_match(MetricBatchSchema::COMMIT, $commit) === 1 ? $commit : null;
        if ($version === null && $commit === null) {
            return null;
        }

        return ['version' => $version ?? 'unknown', 'commit' => $commit];
    }

    public static function rfc(float $t): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) $t).'Z';
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
    }
}
