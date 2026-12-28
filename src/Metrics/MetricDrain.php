<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use Closure;
use RunResq\Sensor\Buffer\RingBuffer;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Contracts\MetricsTransport;
use RunResq\Sensor\Sensor;
use Throwable;

/**
 * Sends queued metric batches, oldest first, from the flush command. It follows the event flusher's schedule (a halted or backing-off
 * sensor sends nothing) and never touches the event ring. A 2xx removes the batch (the `dropped` count it carried was moved into it when it was minted); a 429, 5xx or no
 * answer keeps it for the next run; a 426 (the hub's window has no major 4) drops it, counted as `metrics_dropped_contract`; any other 4xx (the hub does not take metrics yet, or refused the body) discards it and counts
 * `metrics_rejected`. Metrics are droppable: the bug-event path is unaffected by anything here. A 422 (the hub's closed schema refuses a key or a name) takes the optional groups off CUMULATIVELY, newest first: each gated group ({@see MetricCatalog::GATED_GROUPS}),
 * `runtime` (the app's PHP version and database driver, its own memory), `requests`, and the identity keys ({@see MetricBatchSchema::IDENTITY_KEYS}: `release`, `environment`, `hostname`) LAST, because they hold the environment and a bad sample must never cost it. On a 2xx only the group removed last is
 * remembered as refused for an hour ({@see RequestsSupport}); the next batch finds any other. A batch refused with everything removed is dropped, nothing is remembered, and the rest of that run is sent once each.
 */
final class MetricDrain
{
    public const REJECTED = 'metrics_rejected';

    /** A hub whose contract window does not include 4 takes no metrics: the batch is dropped and counted under this name, and bug events are untouched. */
    public const CONTRACT = 'metrics_dropped_contract';

    private const PER_RUN = 10;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var array<string, RequestsSupport> the refusal memory of each {@see MetricCatalog::GATED_GROUPS} group */
    private readonly array $gatedGroups;

    /** @param  RequestsSupport|array<string, RequestsSupport>|null  $gated  one memory is the `db_stats` group's; an array names each group's own */
    public function __construct(
        private readonly MetricBuffer $metrics,
        private readonly MetricsTransport $transport,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        ?Closure $clock = null,
        private readonly ?RequestsSupport $requests = null,
        RequestsSupport|array|null $gated = null,
        private readonly ?RequestsSupport $identity = null,
        private readonly ?RequestsSupport $runtime = null,
        private readonly ?RequestsSupport $business = null,
        private readonly ?RequestsSupport $checks = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->gatedGroups = $gated instanceof RequestsSupport ? ['db_stats' => $gated] : ($gated ?? []);
    }

    public function drain(): void
    {
        try {
            $state = $this->events->state();
            if ($state['halted_version'] === Sensor::VERSION || ($this->clock)() < $state['next_attempt_at']) {
                return;
            }
            $oneShot = false; // after a batch failed with every optional group removed: the rest of this run goes once each (the hub takes 20 batches a minute per installation)
            foreach ($this->metrics->peek(self::PER_RUN) as ['name' => $name, 'batch' => $batch]) {
                // Groups the hub is remembered to refuse are left out from the start.
                foreach ($this->layers() as $layer) {
                    if ($layer['pre'] && $layer['support'] !== null && ! $layer['support']->allowed() && $layer['carries']($batch)) {
                        $batch = $layer['strip']($batch);
                    }
                }
                $layers = array_values(array_filter($this->layers(), fn (array $l): bool => $l['carries']($batch)));
                $first = $this->sendable($batch);
                $status = $first ? $this->send($batch) : 422;
                $stripped = [];
                $unsendable = ! $first;
                $whole = null; // a group that IS the payload (a requests batch carries no sample): not removed while a later group can still be tried
                // A 422 is the closed schema's refusal. Remove the optional groups cumulatively, newest first (gated readings, requests, and the identity last: it holds the environment, and a bad sample must never cost it).
                while ($first && $status === 422 && ! $oneShot && ! $unsendable && ($next = array_shift($layers)) !== null) {
                    $without = $next['strip']($batch);
                    if (! $this->sendable($without) && $layers !== []) {
                        $whole = $next;

                        continue;
                    }
                    $batch = $without;
                    $stripped[] = $next;
                    if ($this->sendable($batch)) {
                        $status = $this->send($batch);
                    } else {
                        $unsendable = true;
                    }
                }
                $last = $stripped === [] ? null : $stripped[array_key_last($stripped)];
                $carriesRequests = array_key_exists('requests', $batch);
                if ($status >= 200 && $status < 300 && ! $unsendable) {
                    $this->metrics->acknowledge($name);
                    if ($carriesRequests) {
                        $this->requests?->accepted();
                    }
                    foreach ($this->layers() as $layer) {
                        if ($layer['support'] !== null && ! in_array($layer['id'], array_column($stripped, 'id'), true) && $layer['carries']($batch)) {
                            $layer['support']->accepted();
                        }
                    }
                    // Only the group removed last is remembered: it is the one whose removal made the hub accept. Any other is found by the next batch.
                    ($last['support'] ?? null)?->refused();
                } elseif ($status === 426) {
                    $this->metrics->discard($name);
                    $this->counter->increment(self::CONTRACT);
                } elseif ($status === 0 || $status === 429 || $status >= 500) {
                    return;
                } else {
                    $this->metrics->discard($name);
                    $this->counter->increment(self::REJECTED);
                    if ($unsendable && $first && $last !== null && $last['id'] !== 'identity') {
                        // The group removed last WAS the payload (a requests batch carries no sample): the hub refuses it, so no more of them for an hour.
                        ($last['support'] ?? null)?->refused();
                    } elseif ($carriesRequests && $status !== 422) {
                        // This hub does not take `requests` (an older hub, or it refused the body): no more request batches for an hour (RequestsSupport).
                        $this->requests?->refused();
                    }
                    if ($whole !== null && $status === 422 && ! $unsendable) {
                        // Even without the identity the hub refuses it: the group that was the payload is what it does not take.
                        $whole['support']?->refused();
                    } elseif ($first && $status === 422 && ! $unsendable) {
                        $oneShot = true; // refused with everything removed: nothing is remembered
                    }
                }
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    /**
     * The status to act on. Anything that is not the hub's own word on the batch (a stranger's page, refusal or redirect) is "no answer": the batch is kept.
     *
     * @param  array<string, mixed>  $batch
     */
    private function send(array $batch): int
    {
        $result = $this->transport->sendMetrics($batch);
        $status = $result->status;

        return $result->taken('accepted') || $result->fromHub() || in_array($status, [413, 426, 429], true) || $status >= 500 ? $status : 0;
    }

    /**
     * The optional groups, newest first (the order they are removed in). `pre` = the memory is checked before the first attempt (the requests memory is not: it decides whether such a batch is minted at all).
     *
     * @return list<array{id: string, support: RequestsSupport|null, pre: bool, carries: Closure(array<string, mixed>): bool, strip: Closure(array<string, mixed>): array<string, mixed>}>
     */
    private function layers(): array
    {
        // The `business` block (features plan part 1) is the newest group, so it goes first: an older hub costs only the block, with its own memory.
        $layers = [['id' => 'business', 'support' => $this->business, 'pre' => true, 'carries' => fn (array $b): bool => array_key_exists('business', $b), 'strip' => fn (array $b): array => array_diff_key($b, ['business' => 1])]];
        foreach (array_reverse(MetricCatalog::GATED_GROUPS, true) as $group => $names) {
            $layers[] = [
                'id' => $group, 'support' => $this->gatedGroups[$group] ?? null, 'pre' => true,
                'carries' => fn (array $b): bool => self::carriesAny($b, $names),
                'strip' => fn (array $b): array => self::withoutNames($b, $names),
            ];
        }
        // `checks` (the app's data checks, features plan part 4) is the newest group after the gated readings: an older hub is only refused it, and the readings, `runtime` and the identity stay.
        $layers[] = ['id' => 'checks', 'support' => $this->checks, 'pre' => true, 'carries' => fn (array $b): bool => array_key_exists('checks', $b), 'strip' => fn (array $b): array => array_diff_key($b, ['checks' => 1])];
        // `runtime` (the app's PHP version and database driver) is its own group with its own memory, removed right after the gated readings and BEFORE `requests` and the identity: an older hub must never cost the environment for a label.
        $layers[] = ['id' => 'runtime', 'support' => $this->runtime, 'pre' => true, 'carries' => fn (array $b): bool => array_key_exists('runtime', $b), 'strip' => fn (array $b): array => array_diff_key($b, ['runtime' => 1])];
        $layers[] = ['id' => 'requests', 'support' => $this->requests, 'pre' => false, 'carries' => fn (array $b): bool => array_key_exists('requests', $b), 'strip' => fn (array $b): array => array_diff_key($b, ['requests' => 1])];
        $layers[] = [
            'id' => 'identity', 'support' => $this->identity, 'pre' => true,
            'carries' => fn (array $b): bool => array_intersect(MetricBatchSchema::IDENTITY_KEYS, array_keys($b)) !== [],
            'strip' => fn (array $b): array => array_diff_key($b, array_flip(MetricBatchSchema::IDENTITY_KEYS)),
        ];

        return $layers;
    }

    /** @param  array<string, mixed>  $batch  @param  list<string>  $names */
    private static function carriesAny(array $batch, array $names): bool
    {
        foreach ((array) ($batch['samples'] ?? []) as $sample) {
            if (is_array($sample) && in_array($sample['metric'] ?? null, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $batch  @param  list<string>  $names  @return array<string, mixed> */
    private static function withoutNames(array $batch, array $names): array
    {
        $batch['samples'] = array_values(array_filter((array) ($batch['samples'] ?? []), fn (mixed $s): bool => ! in_array(is_array($s) ? $s['metric'] ?? null : null, $names, true)));

        return $batch;
    }

    /** A batch left with no sample and no `requests` is not sent (the schema would refuse it); it is treated as refused. @param  array<string, mixed>  $batch */
    private function sendable(array $batch): bool
    {
        return ($batch['samples'] ?? []) !== [] || array_key_exists('requests', $batch);
    }
}
