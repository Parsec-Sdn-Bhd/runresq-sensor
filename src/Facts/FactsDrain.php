<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Closure;
use RunResq\Sensor\Buffer\RingBuffer;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Contracts\FactsTransport;
use RunResq\Sensor\Metrics\RequestsSupport;
use RunResq\Sensor\Platform;
use RunResq\Sensor\Sensor;
use Throwable;

/**
 * Sends the next facts document from the scheduled command. It follows the event flusher's schedule (a halted or backing-off sensor sends nothing) and never touches the event ring. One document is held in
 * `pending` until the hub answers: a 2xx removes it; a 429, 5xx or no answer keeps it for the next run; a 413 or 422 drops that document only (counted, one fixed local warning, no content); a 401 keeps it for the shared halt rule; a 404, 426 or any other 4xx (an older hub) discards it, counts `facts_rejected`, and the sensor
 * stops for a day ({@see FactsSupport}). A 413 or 422 of a document carrying `db_tables` (an older hub does not know the key) keeps the document WITHOUT it (and without `db_driver`, which rides with it) for the next run and leaves the key out for an hour. Nothing throws and the host's error path never sees a facts failure; the one thing written to the host's log is a fixed line, once a day, when the hub drops a document (413, 422).
 */
final class FactsDrain
{
    public const REJECTED = 'facts_rejected';

    private const STRANGER = -1;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(
        private readonly FactsAggregator $aggregator,
        private readonly FactsTransport $transport,
        private readonly FactsSupport $support,
        private readonly RingBuffer $events,
        private readonly Counter $counter,
        private readonly string $pendingPath,
        ?Closure $clock = null,
        private readonly ?RequestsSupport $tables = null,
        private readonly ?RequestsSupport $environment = null,
        private readonly ?RequestsSupport $hints = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function drain(): void
    {
        try {
            $state = $this->events->state();
            if ($state['halted_version'] === Sensor::VERSION || ($this->clock)() < $state['next_attempt_at'] || ! $this->support->allowed()) {
                return;
            }
            $doc = $this->pending();
            $builtDaily = $doc !== null ? self::carriesDaily($doc) : $this->support->heartbeatDue();
            $doc ??= $this->aggregator->next($builtDaily, $this->support->lastHealth());
            if ($doc === null) {
                return;
            }
            if ($this->environment !== null && ! $this->environment->allowed()) {
                unset($doc['environment']); // the hub is remembered not to take it (an older hub): an hour without
            }
            if ($this->hints !== null && ! $this->hints->allowed()) {
                unset($doc['index_hints']); // an older hub, remembered: an hour without
            }
            $this->keep($doc);
            $status = $this->send($doc);
            $dailyKept = true; // false once the hub has refused the daily part and the document went without it
            if (($status === 413 || $status === 422) && $this->hints !== null && array_key_exists('index_hints', $doc)) {
                // The newest group goes first: a hub that knows `db_tables` but not `index_hints` takes the document without only the hints, and only the hints are left out for an hour.
                unset($doc['index_hints']);
                $this->keep($doc);
                $status = $this->send($doc);
                if ($status >= 200 && $status < 300) {
                    $this->hints->refused();
                }
            }
            if (($status === 413 || $status === 422) && $this->tables !== null && (array_key_exists('db_tables', $doc) || array_key_exists('db_driver', $doc))) {
                // An older hub's closed schema refuses `db_tables`: an hour without it, and this document goes again at once without it (cumulative: the newest group first).
                unset($doc['db_tables'], $doc['db_driver']); // the driver's name rides with the tables
                $this->keep($doc);
                $status = $this->send($doc);
                if ($status >= 200 && $status < 300) {
                    $this->tables->refused();
                    $dailyKept = array_key_exists('packages', $doc);
                }
            }
            if (($status === 413 || $status === 422) && array_key_exists('packages', $doc) && (count($doc['packages']) > InstalledPackages::LEGACY_MAX || array_key_exists('packages_total', $doc) || array_filter($doc['packages'], fn (array $p): bool => array_key_exists('dev', $p)) !== [])) {
                // A hub older than the raised limit and the two new keys: once, in exactly the shape it took before (300 rows, a name and a version, no total), before the daily part is given up.
                $doc['packages'] = InstalledPackages::legacy($doc['packages']);
                unset($doc['packages_total']);
                $this->keep($doc);
                $status = $this->send($doc);
            }
            if (($status === 413 || $status === 422) && array_key_exists('packages', $doc)) {
                // Still refused: the rest of the daily part goes too; the five-minute documents are not held up, and the daily part waits an hour.
                unset($doc['packages']);
                $this->keep($doc);
                $status = $this->send($doc);
                $dailyKept = false;
            }
            $environmentRemoved = false;
            if (($status === 413 || $status === 422) && array_key_exists('environment', $doc)) {
                // Last of all, and only now: the environment is the one group whose loss files staging's facts under production, so every other optional part goes first. A hub that takes the document without it is remembered for an hour.
                unset($doc['environment']);
                $this->keep($doc);
                $status = $this->send($doc);
                if ($status >= 200 && $status < 300) {
                    // Only the environment is remembered: the daily part was taken off on the way (the removal is cumulative), not refused by itself, so it stays due and goes on the next run.
                    $this->environment?->refused();
                    $environmentRemoved = true;
                }
            }
            if (! $dailyKept && ! $environmentRemoved && $status >= 200 && $status < 300) {
                $this->support->dailyRefused();
            }
            if ($status >= 200 && $status < 300) {
                if ($this->tables !== null && array_key_exists('db_tables', $doc)) {
                    $this->tables->accepted();
                }
                if ($this->hints !== null && array_key_exists('index_hints', $doc)) {
                    $this->hints->accepted();
                }
                if (array_key_exists('environment', $doc)) {
                    $this->environment?->accepted();
                }
                @unlink($this->pendingPath);
                $codes = $doc['health']['codes'] ?? null;
                $this->support->sent(is_array($codes) ? array_values(array_filter($codes, 'is_string')) : null, $builtDaily && $dailyKept && ! $environmentRemoved);
            } elseif ($status === 413 || $status === 422) {
                // The hub refused THIS document: drop it only, count it, say so once locally with no content, and keep sending.
                @unlink($this->pendingPath);
                $this->counter->increment(self::REJECTED);
                if ($builtDaily) {
                    $this->support->dailyRefused(); // refused with every optional part removed too: the daily part (and the table listing it costs) waits an hour, as when only it was refused
                }
                if (! $this->support->warned()) {
                    Platform::warning('RunRESQ sensor: the hub refused a facts document and it was dropped.');
                }
            } elseif ($status === 401) {
                // A refused key: the shared halt rule (the flusher's) owns the stop; until it speaks keep the document and ask again in an hour, not every minute.
                $this->support->backoff(3600);
            } elseif ($status === self::STRANGER) {
                $this->support->backoff(3600); // kept: asked again in an hour
            } elseif ($status !== 0 && $status !== 429 && $status < 500) {
                @unlink($this->pendingPath);
                $this->counter->increment(self::REJECTED);
                $this->support->refused();
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    /**
     * The status of the hub's own answer. A sign-in page also says 200 and a proxy or a firewall 4xx: neither takes a document nor refuses it.
     *
     * @param  array<string, mixed>  $doc
     */
    private function send(array $doc): int
    {
        $result = $this->transport->sendFacts($doc);
        $status = $result->status;
        $hubs = $result->taken('accepted') || $result->fromHub() || in_array($status, [0, 413, 426, 429], true) || $status >= 500;

        return $hubs ? $status : self::STRANGER;
    }

    /** @param  array<string, mixed>  $doc */
    private static function carriesDaily(array $doc): bool
    {
        return array_key_exists('packages', $doc) || array_key_exists('db_tables', $doc) || array_key_exists('index_hints', $doc) || array_key_exists('db_driver', $doc);
    }

    /** @return array<string, mixed>|null */
    private function pending(): ?array
    {
        $doc = json_decode((string) @file_get_contents($this->pendingPath), true);
        if (is_array($doc) && FactsSchema::errors($doc) === []) {
            return $doc;
        }
        @unlink($this->pendingPath);

        return null;
    }

    /** @param  array<string, mixed>  $doc */
    private function keep(array $doc): void
    {
        $dir = dirname($this->pendingPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        @file_put_contents($this->pendingPath, (string) json_encode($doc, JSON_UNESCAPED_SLASHES));
    }
}
