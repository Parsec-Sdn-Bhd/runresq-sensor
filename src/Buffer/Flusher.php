<?php

declare(strict_types=1);

namespace RunResq\Sensor\Buffer;

use Closure;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Contracts\RelayTransport;
use RunResq\Sensor\Contracts\ReportQueue;
use RunResq\Sensor\Contracts\Transport;
use RunResq\Sensor\Platform;
use RunResq\Sensor\Scrub\PiiRulesStore;
use RunResq\Sensor\Scrub\Scrubber;
use RunResq\Sensor\Sensor;
use RunResq\Sensor\Transport\HttpTransport;
use RunResq\Sensor\Transport\Result;
use RunResq\Sensor\Wire\EventEncoder;
use Throwable;

/**
 * Drains the buffer to the hub, oldest first, with each event's own `occurred_at` (it was stored encoded, never
 * rewritten). It runs after the host's response and from the scheduler, never inside a request that is still being
 * answered, and is bounded: at most BATCH events a request (the hub's per-request cap) and a time budget a run.
 *
 * Statuses: 2xx delivers the batch except the indices the hub names as rejected (`data.errors`), which are
 * discarded and counted; a 4xx that is not in the hub's words may be about ONE event (a web firewall): the events are then sent singly, the refused ones are set aside and tried again later, and if the first two are
 * both refused it is the whole connection, so the sensor waits (three requests a round at most). 422 in the hub's words means the whole batch was refused (discard and count it); 413 halves the batch and a single
 * event that is too large is discarded and counted; 429, 408, 5xx and no answer keep the events and back off (honouring
 * Retry-After up to the cap); 401 and 403 keep them, raise an alarm once (when the hub itself said so) and probe at the backed-off cadence; 426 stops
 * sending until the sensor's version changes, with an alarm once; any other answer of the hub keeps them too (only its 400, 413 and 422 give events up).
 */
final class Flusher
{
    /** The ingest contract's cap: at most 100 events a request (more is a 422 malformed_payload). */
    public const BATCH = 100;

    /** After the host's response: a few seconds, so a worker is not held long when the hub is slow but not down (W7-5 PK-1); the scheduler's command works the backlog. */
    public const AFTER_RESPONSE_BUDGET_SECONDS = 3;

    /** From the scheduler's command: it runs alone, once a minute. */
    public const COMMAND_BUDGET_SECONDS = 50;

    public const REJECTED = 'rejected_events';

    public const UPGRADE_REQUIRED = 'upgrade_required';

    private bool $scheduled = false;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(string): void */
    private readonly Closure $alarm;

    /**
     * @param  Closure(): float|null  $clock
     * @param  Closure(): float|null  $random  [0, 1] for the jitter; the Backoff default when null
     * @param  Closure(string): void|null  $alarm  receives the alarm's message; the host's log (critical) by default
     */
    public function __construct(
        private readonly RingBuffer $buffer,
        private readonly Transport $transport,
        private readonly Counter $counter,
        private readonly string $lockPath,
        ?Closure $clock = null,
        private readonly ?Closure $random = null,
        ?Closure $alarm = null,
        private readonly string $version = Sensor::VERSION,
        private readonly ?ClosingReport $closing = null,
        private readonly ?ReportQueue $reports = null,
        private readonly ?CountsReport $counts = null,
        private readonly ?PiiRulesStore $piiRules = null,
        private readonly ?self $browser = null,
        private readonly bool $fetchesRules = true,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
        $this->alarm = $alarm ?? function (string $message): void {
            Platform::critical($message);
        };
    }

    /**
     * Registers one flush for after the response. The flag is cleared when it runs, so a long-lived worker schedules the
     * next one too.
     *
     * @param  Closure(Closure): void  $afterResponse  the host's `terminating`
     */
    public function scheduleAfterResponse(Closure $afterResponse): void
    {
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        $afterResponse(function (): void {
            $this->scheduled = false;
            try {
                $this->flushIfDue(self::AFTER_RESPONSE_BUDGET_SECONDS);
            } catch (Throwable) {
                // Never into the host.
            }
        });
    }

    /** Flushes if the schedule says it is time and the sensor is not stopped by a 426. */
    public function flushIfDue(int $budgetSeconds): void
    {
        $state = $this->buffer->state();
        if ($state['halted_version'] === $this->version || ($this->clock)() < $state['next_attempt_at']) {
            // Events are not due (or stopped by a 426); the widget reports keep their own schedule.
            if ($this->reports !== null) {
                $this->withLock($budgetSeconds, false);
            }

            return;
        }
        $this->flush($budgetSeconds);
    }

    public function flush(int $budgetSeconds): void
    {
        $this->withLock($budgetSeconds, true);
    }

    /** The one lock of a flush; the widget reports are drained on every path out of it, after the events (or alone when events are not due). */
    private function withLock(int $budgetSeconds, bool $events): void
    {
        $lock = @fopen($this->lockPath, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            if ($events) {
                // An install that has never fetched the client's privacy rules asks BEFORE its first events leave; a failed request holds nothing back.
                $first = $this->piiRules !== null && ! $this->piiRules->fetched() && $this->refreshRules();
                $this->flushEvents($budgetSeconds);
                if (! $first) {
                    $this->refreshRules();
                }
            }
        } finally {
            try {
                $this->reports?->drain($budgetSeconds);
                // The hub answers events: a halted or backing-off sensor does not add a call that would wait for the same refusal.
                $state = $this->buffer->state();
                if ($state['halted_version'] !== $this->version && ($this->clock)() >= $state['next_attempt_at']) {
                    $this->counts?->send();
                }
                // Part 12: the browser errors' own buffer, after everything the server reported (its own lock, schedule and backoff).
                $this->browser?->flushIfDue($budgetSeconds);
            } catch (Throwable) {
                // Never into the host, and never into the events' lock release below.
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The flush's own call for the client's PII rules; the capture path only reads the file. True when it was asked (a failure is swallowed by the store). */
    private function refreshRules(): bool
    {
        $state = $this->buffer->state();
        // Same gate as the counts report: a halted or backing-off sensor adds no call that would wait for the same refusal.
        if (! $this->fetchesRules || $this->piiRules === null || ! $this->transport instanceof RelayTransport || $state['halted_version'] === $this->version || ($this->clock)() < $state['next_attempt_at']) {
            return false;
        }
        $this->piiRules->refreshIfStale($this->transport);

        return true;
    }

    /**
     * Waiting events, cleaned with the client's rules as they are NOW on their way out: one captured before the rules were fetched does not leave without them.
     *
     * @param  list<array<string, mixed>>  $events  wire events
     * @return list<array<string, mixed>>
     */
    private function cleaned(array $events): array
    {
        // Credential headers go first, rules or none: an event an older version left waiting may still hold one.
        $events = array_map(function (array $event): array {
            foreach ((array) ($event['request_context']['headers'] ?? []) as $i => $pair) {
                if (is_array($pair) && is_string($pair['name'] ?? null) && Scrubber::credentialHeader($pair['name'])) {
                    $event['request_context']['headers'][$i]['value'] = Scrubber::REDACTED;
                }
            }

            return $event;
        }, $events);
        $rules = $this->piiRules?->rules() ?? [];
        if ($rules === []) {
            return $events;
        }
        $scrubber = new Scrubber(rules: $rules);

        return array_map(function (array $event) use ($scrubber): array {
            if (is_string($event['message'] ?? null)) {
                $event['message'] = $scrubber->scrubText($event['message'], database: Scrubber::databaseClass((string) ($event['exception_class'] ?? '')));
            }
            if (is_string($event['route'] ?? null)) {
                $event['route'] = $scrubber->scrub($event['route']);
            }
            if (is_string($event['request_context']['url_path'] ?? null)) {
                $event['request_context']['url_path'] = $scrubber->scrub($event['request_context']['url_path']);
            }
            foreach (['headers', 'input'] as $field) {
                foreach ((array) ($event['request_context'][$field] ?? []) as $i => $pair) {
                    if (is_array($pair) && is_string($pair['name'] ?? null) && is_string($pair['value'] ?? null)) {
                        // Scrubbed under its own name, so that a rule about a field name reaches it.
                        $clean = (array) $scrubber->scrub([$pair['name'] => $pair['value']]);
                        $event['request_context'][$field][$i]['value'] = reset($clean);
                    }
                }
            }

            return $event;
        }, $events);
    }

    /** Runs under the flush lock. */
    private function flushEvents(int $budgetSeconds): void
    {
        $this->buffer->enforce();
        $this->closing?->startOfFlush();
        $started = ($this->clock)();
        $size = self::BATCH;
        $sent = false;
        while (! $sent || ($this->clock)() - $started + HttpTransport::TIMEOUT_SECONDS <= $budgetSeconds) {
            $entries = $this->buffer->peek($size);
            if ($entries === []) {
                if ($this->retrySetAside($started, $budgetSeconds)) {
                    $this->closeWindow();
                }

                return;
            }
            $sent = true;
            $result = $this->transport->send((new EventEncoder)->batch($this->cleaned(array_column($entries, 'event'))));
            $ids = array_column($entries, 'id');
            $status = $result->status;
            if ($result->taken('accepted')) {
                $this->delivered($ids, $result->body);
                $size = self::BATCH;
                if ($this->deferred($result->body)) {
                    return;
                }
            } elseif ($status === 413 && count($ids) > 1) {
                $size = intdiv(count($ids), 2);
            } elseif ($status === 413 || $result->refusedEvents()) {
                $this->discard($ids);
            } elseif ($result->refusedByStranger()) {
                if (! $this->isolate($entries, $result, $started, $budgetSeconds)) {
                    return;
                }
            } else {
                $this->stop($result);

                return;
            }
        }
    }

    /**
     * A stranger refused a batch. The oldest and the newest go alone first: when both are refused it is the connection, and the rest are not asked; else every other one goes alone, and only the refused are set aside.
     *
     * @param  list<array{id: string, event: array<string, mixed>, buffered_at: string}>  $entries
     * @return bool whether the flush goes on
     */
    private function isolate(array $entries, Result $batch, float $started, int $budgetSeconds): bool
    {
        if (count($entries) === 1) {
            $this->buffer->setAside(array_column($entries, 'id'));
            $this->stop($batch);

            return false;
        }
        $ordered = [array_shift($entries), array_pop($entries), ...$entries];
        $passed = false;
        $refused = [];
        foreach ($ordered as $n => $entry) {
            if ($n >= 2 && (! $passed || ($this->clock)() - $started + HttpTransport::TIMEOUT_SECONDS > $budgetSeconds)) {
                break;
            }
            $answer = $this->alone($entry);
            if ($answer === null) {
                $this->buffer->setAside($refused);

                return false;
            }
            if ($answer) {
                $passed = true;
            } else {
                $refused[] = $entry['id'];
            }
        }
        $this->buffer->setAside($refused);
        if (! $passed) {
            $this->stop($batch);
        }

        return $passed;
    }

    /**
     * The events set aside whose pause is over, each alone, until one is refused again.
     *
     * @return bool false when nothing more can be sent now
     */
    private function retrySetAside(float $started, int $budgetSeconds): bool
    {
        foreach ($this->buffer->setAsideDue() as $entry) {
            if (($this->clock)() - $started + HttpTransport::TIMEOUT_SECONDS > $budgetSeconds) {
                break;
            }
            $answer = $this->alone($entry);
            if ($answer === null) {
                return false;
            }
            if (! $answer) {
                $this->buffer->setAside([$entry['id']]);
                break;
            }
        }

        return true;
    }

    /**
     * One event sent alone.
     *
     * @param  array{id: string, event: array<string, mixed>, buffered_at: string}  $entry
     * @return bool|null true when the hub answered for it, false when a stranger refused it, null when nothing more can be sent now
     */
    private function alone(array $entry): ?bool
    {
        $result = $this->transport->send((new EventEncoder)->batch($this->cleaned([$entry['event']])));
        if ($result->taken('accepted')) {
            $this->delivered([$entry['id']], $result->body);

            return $this->deferred($result->body) ? null : true;
        }
        if ($result->status === 413 || $result->refusedEvents()) {
            $this->discard([$entry['id']]);

            return true;
        }
        if ($result->refusedByStranger()) {
            return false;
        }
        $this->stop($result);

        return null;
    }

    /** Nothing more can be sent: a 426 halts, anything else keeps the events and waits. */
    private function stop(Result $result): void
    {
        if ($result->status === 426) {
            $this->halt();

            return;
        }
        if ($result->refusedKey()) {
            $this->raise('unauthorized', 'RunRESQ sensor: the hub refused the API key (401/403); events are kept and retried.');
        }
        $this->backOff($result->retryAfter);
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>|null  $body  `{data: {accepted, rejected, errors: [{index, code}]}}`
     */
    private function delivered(array $ids, ?array $body): void
    {
        $rejected = [];
        // The receiver's envelope: {data: {accepted, rejected, errors: [{index, code}]}}.
        foreach ((array) ($body['data']['errors'] ?? []) as $error) {
            $index = is_array($error) ? ($error['index'] ?? null) : null;
            if (is_int($index) && isset($ids[$index])) {
                $rejected[$index] = $ids[$index];
            }
        }
        $this->buffer->acknowledge(array_values(array_diff_key($ids, $rejected)));
        $this->discard(array_values($rejected));
        $this->buffer->mutate(function (array &$meta): void {
            $meta['attempt'] = 0;
            $meta['next_attempt_at'] = 0.0;
            $meta['halted_version'] = null;
            $meta['alarms'] = [];
        });
    }

    /**
     * a 2xx whose `data.buffer_until` is a valid RFC 3339 UTC instant still ahead means the hub is in a maintenance window it has announced. What it accepted was acknowledged as usual; the sensor
     * makes its NEXT call at that instant or after the backoff cap, whichever is first (the cap is the existing 300 s), so it calls less often, never not at all, and the buffer drains within five minutes of the window's close. A value that is
     * not a string, not that format, or not in the future is ignored (the key is optional and an older hub never sends it).
     *
     * @param  array<string, mixed>|null  $body
     */
    private function deferred(?array $body): bool
    {
        $until = $body['data']['buffer_until'] ?? null;
        if (! is_string($until)) {
            return false;
        }
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $until, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($at === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return false;
        }
        $now = ($this->clock)();
        $wait = (float) $at->getTimestamp() - $now;
        if ($wait <= 0.0) {
            return false;
        }
        $this->buffer->mutate(function (array &$meta) use ($now, $wait): void {
            $meta['next_attempt_at'] = $now + min($wait, (float) Backoff::CAP_SECONDS);
        });

        return true;
    }

    /** @param  list<string>  $ids */
    private function discard(array $ids): void
    {
        $this->buffer->discard($ids);
        foreach ($ids as $unused) {
            $this->count(self::REJECTED);
        }
    }

    private function halt(): void
    {
        $this->count(self::UPGRADE_REQUIRED);
        $this->raise('upgrade_required', 'RunRESQ sensor: the hub requires a newer contract (426); sending is stopped until the sensor package is upgraded.');
        $version = $this->version;
        $this->buffer->mutate(function (array &$meta) use ($version): void {
            $meta['halted_version'] = $version;
        });
    }

    /**
     * The buffer is empty: the closing report, if a failure window or an eviction is owed one. An answer that
     * is not a delivery is routed as an events answer is: 426 halts, 401/403 alarm, the rest back off.
     */
    private function closeWindow(): void
    {
        $result = $this->closing?->send();
        if ($result === null) {
            return;
        }
        if ($result->status === 426) {
            $this->halt();
        } else {
            if ($result->refusedKey()) {
                $this->raise('unauthorized', 'RunRESQ sensor: the hub refused the API key (401/403); events are kept and retried.');
            }
            $this->backOff($result->retryAfter);
        }
    }

    private function backOff(?int $retryAfter): void
    {
        $this->closing?->openWindow();
        $now = ($this->clock)();
        $this->buffer->mutate(function (array &$meta) use ($now, $retryAfter): void {
            $meta['attempt'] = (int) $meta['attempt'] + 1;
            $delay = Backoff::delay((int) $meta['attempt'], $this->random);
            if ($retryAfter !== null) {
                $delay = max($delay, (float) min($retryAfter, Backoff::CAP_SECONDS));
            }
            $meta['next_attempt_at'] = $now + $delay;
        });
    }

    /** Raises an alarm once until a delivery succeeds. */
    private function raise(string $kind, string $message): void
    {
        $raised = false;
        $this->buffer->mutate(function (array &$meta) use ($kind, &$raised): void {
            if (! in_array($kind, $meta['alarms'], true)) {
                $meta['alarms'][] = $kind;
                $raised = true;
            }
        });
        if ($raised) {
            try {
                ($this->alarm)($message);
            } catch (Throwable) {
                // An alarm that cannot be raised must not become the outage.
            }
        }
    }

    private function count(string $name): void
    {
        try {
            $this->counter->increment($name);
        } catch (Throwable) {
            // The counter must not become the outage either.
        }
    }
}
