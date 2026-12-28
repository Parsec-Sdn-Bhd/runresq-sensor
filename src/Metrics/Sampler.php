<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use Closure;
use RunResq\Sensor\Buffer\RingBuffer;
use RunResq\Sensor\Business\BusinessReporter;
use RunResq\Sensor\Contracts\Counter;
use Throwable;

/**
 * Takes one reading of every monitor type and queues it as a metrics batch (never in a request: this runs from the scheduler, with
 * `withoutOverlapping`). Every collector runs inside its own try/catch, so a failing one costs its own metrics and a count
 * (`sampler_failures`), never the others, and a whole-run guard means nothing here can raise into the host. The total time budget is
 * checked between collectors.
 */
final class Sampler
{
    public const BUDGET_SECONDS = 5;

    public const FAILURES = 'sampler_failures';

    public const BUDGET_EXCEEDED = 'sampler_budget_exceeded';

    public const DROPPED = 'metrics_dropped';

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  list<Collector>  $collectors
     * @param  Closure(): string  $hostScope
     * @param  Closure(): string  $dbScope
     */
    public function __construct(
        private readonly array $collectors,
        private readonly MetricBuffer $metrics,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        private readonly ?string $instance,
        private readonly Closure $hostScope,
        private readonly Closure $dbScope,
        ?Closure $clock = null,
        private readonly int $budgetSeconds = self::BUDGET_SECONDS,
        /** @var array<string, mixed> the batch's step 2 keys ({@see MetricBatch::build()}) */
        private readonly array $identity = [],
        private readonly ?ExtraDatabases $extras = null,
        private readonly ?BusinessReporter $business = null,
        /** @var Closure(): (list<array<string, mixed>>|null)|null the data checks block of the next main batch (null when there is nothing to say) */
        private readonly ?Closure $checks = null,
        /** @var Closure(list<array<string, mixed>>): void|null called with the checks block once a batch that carries it is queued: the runs in it are then sent */
        private readonly ?Closure $checksSent = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function sample(): void
    {
        $this->sampleMain();
        $this->sampleExtras();
    }

    /** The extra database connections, last and in a batch of their own, after the main batch is saved: an unreachable one can delay only itself. */
    private function sampleExtras(): void
    {
        if ($this->extras === null) {
            return;
        }
        try {
            if (! $this->extras->any()) {
                return;
            }
            $at = MetricBatch::rfc(($this->clock)());
            $samples = [];
            foreach ($this->extras->collect() as [$metric, $subject, $value, $scope]) {
                if (MetricCatalog::has($metric)) {
                    $samples[] = ['metric' => $metric, 'subject' => $subject, 'scope' => $scope, 'value' => $value, 'sampled_at' => $at];
                }
            }
            if ($samples === []) {
                return;
            }
            $batch = MetricBatch::build($samples, $this->instance, null, $at, null, $this->identity);
            if (MetricBatchSchema::errors($batch) !== []) {
                $this->count(self::FAILURES);

                return;
            }
            if (! $this->metrics->offer($batch, $this->events)) {
                $this->count(self::DROPPED);
            }
        } catch (Throwable) {
            $this->count(self::FAILURES);
        }
    }

    /** @return list<array<string, mixed>>|null never throws: a block that cannot be read is no block */
    private function block(): ?array
    {
        try {
            return ($this->checks)();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param  list<array<string, mixed>>  $block */
    private function markChecksSent(array $block): void
    {
        try {
            if ($this->checksSent !== null) {
                ($this->checksSent)($block);
            }
        } catch (Throwable) {
            // A run not marked goes out again: never into the host.
        }
    }

    private function sampleMain(): void
    {
        $pending = null;
        $pendingBusiness = null;
        try {
            $started = ($this->clock)();
            $at = MetricBatch::rfc($started);
            $samples = [];
            foreach ($this->collectors as $collector) {
                if (($this->clock)() - $started >= $this->budgetSeconds) {
                    $this->count(self::BUDGET_EXCEEDED);

                    break;
                }
                try {
                    foreach ($collector->collect() as [$metric, $subject, $value]) {
                        if (! MetricCatalog::has($metric)) {
                            continue;
                        }
                        $sample = ['metric' => $metric];
                        if ($subject !== null) {
                            $sample['subject'] = $subject;
                        }
                        $sample['scope'] = str_starts_with($metric, 'db.') ? ($this->dbScope)() : ($this->hostScope)();
                        $sample['value'] = $value;
                        $sample['sampled_at'] = $at;
                        $samples[] = $sample;
                    }
                } catch (Throwable) {
                    $this->count(self::FAILURES);
                }
            }
            if ($samples === []) {
                return;
            }
            // The drops move out of the counter into this batch (one locked step); until the buffer has the batch, a failure puts them back.
            $taken = $this->metrics->take();
            $pending = $taken;
            // Business counts move into the batch the same way (features plan part 1): they go back when the batch is not kept, and are the batch's once it is offered.
            $business = $this->business?->take();
            $pendingBusiness = $business['taken'] ?? null;
            $checks = $this->checks === null ? null : $this->block();
            $batch = MetricBatch::build($samples, $this->instance, $taken, $at, null, $this->identity, $business['block'] ?? null, $checks);
            if (($business !== null || $checks !== null) && MetricBatchSchema::errors($batch) !== []) {
                $plain = MetricBatch::build($samples, $this->instance, $taken, $at, null, $this->identity); // a block the schema refuses must never cost the samples
                if (MetricBatchSchema::errors($plain) === []) {
                    $batch = $plain;
                    $this->count(self::FAILURES);
                }
            }
            if (MetricBatchSchema::errors($batch) !== []) {
                $this->count(self::FAILURES);

                return;
            }
            $queued = $this->metrics->offer($batch, $this->events);
            $pending = null;
            if ($queued && array_key_exists('business', $batch)) {
                $pendingBusiness = null; // the saved batch holds them now; a batch the buffer dropped, or one that went without the block, gives them back
            }
            if ($queued && $checks !== null && array_key_exists('checks', $batch)) {
                $this->markChecksSent($checks);
            }
            if (! $queued) {
                $this->count(self::DROPPED);
            }
        } catch (Throwable) {
            $this->count(self::FAILURES);
        } finally {
            $this->metrics->restore($pending);
            if ($pendingBusiness !== null) {
                $this->business?->restore($pendingBusiness);
            }
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage.
        }
    }
}
