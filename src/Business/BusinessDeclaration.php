<?php

declare(strict_types=1);

namespace RunResq\Sensor\Business;

use RunResq\Sensor\Metrics\MetricBatchSchema;

/**
 * What the app declares it expects (config `runresq-sensor.business`): `heartbeats` (name => every_minutes: the name must report at least that often) and `counts` (name => per_minutes, or [per_minutes, at_least]:
 * the amount counted over that period should be at least `at_least`; none = only recorded). A name the hub's schema would refuse, a period out of range, a name declared twice and every name past the ceiling are left out
 * and counted in `rejected`, so one bad line never costs the rest.
 */
final class BusinessDeclaration
{
    /** @param  array<string, int>  $heartbeats  @param  array<string, array{per_minutes: int, at_least: int|null}>  $counts */
    private function __construct(public readonly array $heartbeats, public readonly array $counts, public readonly int $rejected) {}

    public static function fromConfig(mixed $config): self
    {
        $config = is_array($config) ? $config : [];
        /** @var array<string, int> $heartbeats */
        $heartbeats = [];
        /** @var array<string, array{per_minutes: int, at_least: int|null}> $counts */
        $counts = [];
        $rejected = 0;
        $minutes = fn (mixed $m): bool => is_int($m) && $m >= 1 && $m <= MetricBatchSchema::BUSINESS_MAX_MINUTES;
        foreach ((array) ($config['heartbeats'] ?? []) as $name => $every) {
            if (! is_string($name) || ! MetricBatchSchema::businessName($name) || ! $minutes($every) || isset($heartbeats[$name]) || isset($counts[$name]) || count($heartbeats) + count($counts) >= MetricBatchSchema::MAX_BUSINESS) {
                $rejected++;

                continue;
            }
            $heartbeats[$name] = $every;
        }
        foreach ((array) ($config['counts'] ?? []) as $name => $rule) {
            $per = is_array($rule) ? ($rule['per_minutes'] ?? null) : $rule;
            $least = is_array($rule) ? ($rule['at_least'] ?? null) : null;
            if (! is_string($name) || ! MetricBatchSchema::businessName($name) || ! $minutes($per) || isset($heartbeats[$name]) || isset($counts[$name]) || count($heartbeats) + count($counts) >= MetricBatchSchema::MAX_BUSINESS
                || ($least !== null && (! is_int($least) || $least < 1 || $least > MetricBatchSchema::MAX_COUNT))) {
                $rejected++;

                continue;
            }
            $counts[$name] = ['per_minutes' => $per, 'at_least' => $least];
        }

        return new self($heartbeats, $counts, $rejected);
    }

    public function declares(string $name, string $kind): bool
    {
        return $kind === 'heartbeat' ? isset($this->heartbeats[$name]) : isset($this->counts[$name]);
    }
}
