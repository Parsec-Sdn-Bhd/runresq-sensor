<?php

declare(strict_types=1);

namespace RunResq\Sensor\Business;

use Closure;
use RunResq\Sensor\Metrics\MetricBatch;
use RunResq\Sensor\RunResq;
use Throwable;

/**
 * The app's side of business heartbeats and counts (features plan part 1). {@see RunResq::heartbeat()} and {@see RunResq::count()} land here: a name the app did not declare is ignored with ONE log
 * line per name and process, nothing ever throws, and nothing touches the client's database. The sampler asks for the batch's `business` block ({@see self::take()}); a batch that is not saved gives the counts back ({@see self::restore()}).
 */
final class BusinessReporter
{
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var array<string, true> */
    private array $warned = [];

    /** @param  (Closure(string): void)|null  $warn  where the one log line goes (the host's logger) */
    public function __construct(
        private readonly BusinessDeclaration $declared,
        private readonly BusinessStore $store,
        ?Closure $clock = null,
        private readonly ?Closure $warn = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function heartbeat(string $name): void
    {
        try {
            if ($this->declaredAs($name, 'heartbeat')) {
                $this->store->beat($name, ($this->clock)());
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    public function count(string $name, int $amount = 1): void
    {
        try {
            if ($amount > 0 && $this->declaredAs($name, 'count')) {
                $this->store->add($name, $amount);
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    /**
     * The `business` block of a batch, and the amounts it took out of the store (to give back with {@see self::restore()}). Always a block, with empty lists when nothing is declared: it tells the hub that
     * nothing is. Null only when the store could not be read (the batch goes without a block, which says nothing).
     *
     * @return array{block: array{heartbeats: list<array<string, mixed>>, counts: list<array<string, mixed>>}, taken: array<string, int>}|null
     */
    public function take(): ?array
    {
        try {
            if ($this->declared->heartbeats === [] && $this->declared->counts === []) {
                return ['block' => ['heartbeats' => [], 'counts' => []], 'taken' => []];
            }
            $state = $this->store->take(array_keys($this->declared->heartbeats), array_keys($this->declared->counts));
            if ($state === null) {
                return null;
            }
            $heartbeats = [];
            foreach ($this->declared->heartbeats as $name => $every) {
                $beat = $state['beats'][$name] ?? null;
                $heartbeats[] = ['name' => $name, 'every_minutes' => $every, 'last_beat_at' => $beat === null ? null : MetricBatch::rfc($beat)];
            }
            $counts = [];
            foreach ($this->declared->counts as $name => $rule) {
                $counts[] = ['name' => $name, 'per_minutes' => $rule['per_minutes'], 'at_least' => $rule['at_least'], 'amount' => $state['counts'][$name] ?? 0];
            }

            return ['block' => ['heartbeats' => $heartbeats, 'counts' => $counts], 'taken' => $state['counts']];
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  array<string, int>  $taken */
    public function restore(array $taken): void
    {
        try {
            if (array_sum($taken) > 0) {
                $this->store->restore($taken);
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    private function declaredAs(string $name, string $kind): bool
    {
        if ($this->declared->declares($name, $kind)) {
            return true;
        }
        $key = $kind.':'.$name;
        if (! isset($this->warned[$key])) {
            $this->warned[$key] = true;
            try {
                if ($this->warn !== null) {
                    ($this->warn)("RunRESQ: the {$kind} \"{$name}\" is not declared in config runresq-sensor.business, so it is ignored.");
                }
            } catch (Throwable) {
                // Never into the host.
            }
        }

        return false;
    }
}
