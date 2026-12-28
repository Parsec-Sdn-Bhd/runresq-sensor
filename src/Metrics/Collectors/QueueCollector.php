<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics\Collectors;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Str;
use RunResq\Sensor\Metrics\Collector;
use RunResq\Sensor\Metrics\MetricTargets;
use Throwable;

final class QueueCollector implements Collector
{
    /** @param  list<string>  $queues  the queues to read; empty means the connection's configured queue, with the failed count of the whole failer as before */
    public function __construct(private readonly Application $app, private readonly array $queues = []) {}

    public function collect(): array
    {
        $config = $this->app['config'];
        $connection = (string) $config->get('queue.default');
        $configured = (string) ($config->get("queue.connections.$connection.queue") ?: 'default');
        $own = $this->queues !== [] ? [] : $this->horizonQueues($config);
        // Horizon may be installed beside an app that queues elsewhere (its stock config names Redis's `default`): the app's own queue is always read, on its own connection, and wins over a Horizon queue of the same name.
        if ($own !== [] && ! in_array($config->get("queue.connections.$connection.driver"), [null, 'redis', 'sync', 'null'], true)) {
            $own = [$configured => $connection] + $own;
        }
        $named = $this->queues !== [] ? $this->queues : array_map('strval', array_keys($own));
        $out = [];
        foreach ($named === [] ? [$configured] : $named as $queue) {
            $this->read($config, $own[$queue] ?? $connection, $queue, $named !== [], $out);
        }

        return $out;
    }

    /**
     * The queues Horizon is set to work, when the install names none, each with the connection ITS supervisor works on: the supervisors of the first environment whose name matches the app's (`production`, or a
     * pattern such as `prod*`), each merged over its entry in `defaults` (a supervisor only in the defaults counts), up to {@see MetricTargets::MAX} queues, identifiers only. A supervisor on a connection that is not a
     * Redis queue connection of this app is left out: it cannot be read, and a queue that cannot be read sends nothing. A queue name under two connections is read on the first.
     *
     * @return array<string, string> queue => connection
     */
    private function horizonQueues(Repository $config): array
    {
        $environment = $config->get('horizon.env') ?: $config->get('app.env');
        $defaults = (array) $config->get('horizon.defaults', []);
        $names = [];
        foreach ((array) $config->get('horizon.environments', []) as $pattern => $supervisors) {
            if (! is_string($pattern) || ! is_string($environment) || ! Str::is($pattern, $environment) || ! is_array($supervisors)) {
                continue;
            }
            // Horizon works the supervisors of the FIRST environment that matches, each merged over its entry in the defaults; supervisors only in the defaults count too
            foreach (array_replace_recursive($defaults, $supervisors) as $entry) {
                $on = is_array($entry) ? ($entry['connection'] ?? 'redis') : null;
                if (! is_array($entry) || ! is_string($on) || $config->get("queue.connections.$on.driver") !== 'redis') {
                    continue;
                }
                $queue = $entry['queue'] ?? null;
                foreach (is_array($queue) ? $queue : [$queue] as $one) {
                    foreach (is_string($one) ? explode(',', $one) : [] as $part) {
                        $names[trim($part)] ??= $on;
                    }
                }
            }
            break;
        }

        $out = [];
        foreach (MetricTargets::queues(implode(',', array_map('strval', array_keys($names))))[0] as $queue) {
            $out[$queue] = $names[$queue];
        }

        return $out;
    }

    /** One reading at a time: a failing read costs its own reading, never the others. @param  list<array{0: string, 1: ?string, 2: int|float}>  $out */
    private function read(Repository $config, string $connection, string $queue, bool $perQueue, array &$out): void
    {
        if ($connection !== 'sync' && $connection !== 'null') {
            $this->quietly(function () use ($connection, $queue, &$out): void {
                $out[] = ['queue.depth', $queue, (int) $this->app['queue']->connection($connection)->size($queue)];
            });
            $this->quietly(function () use ($connection, $queue, &$out): void {
                $age = $this->oldestAge($connection, $queue);
                if ($age !== null) {
                    $out[] = ['queue.oldest_job_age_seconds', $queue, $age];
                }
            });
        }
        $this->quietly(function () use ($connection, $queue, $perQueue, &$out): void {
            $failer = $this->app['queue.failer'];
            if ($failer instanceof CountableFailedJobProvider) {
                $out[] = ['queue.failed_jobs', $queue, $perQueue ? $failer->count($connection, $queue) : $failer->count()];
            }
        });
    }

    /**
     * Seconds the oldest job that is due and waiting has been due: a delayed job is not old until its time comes, and a job being worked is not waiting. 0 when the queue was read and nothing waits (an alert
     * can only close on a 0); null when the age cannot be known, which sends nothing.
     */
    private function oldestAge(string $connection, string $queue): ?int
    {
        $queueConnection = $this->app['queue']->connection($connection);
        if ($queueConnection instanceof DatabaseQueue) {
            // Laravel 11 before the method existed: the same question asked of the table.
            $due = method_exists($queueConnection, 'creationTimeOfOldestPendingJob') // @phpstan-ignore function.alreadyNarrowedType
                ? $queueConnection->creationTimeOfOldestPendingJob($queue)
                : $queueConnection->getDatabase()->table((string) $this->app['config']->get("queue.connections.$connection.table", 'jobs'))->where('queue', $queue)->whereNull('reserved_at')->where('available_at', '<=', time())->min('available_at');

            return is_numeric($due) ? max(0, time() - (int) $due) : 0;
        }
        if ($queueConnection instanceof RedisQueue) {
            $waiting = $this->redisAge($queueConnection, $queue);
            try {
                $due = $this->redisDelayedDueAge($queueConnection, $queue);
            } catch (Throwable) {
                $due = null; // the delayed set could not be read: the waiting list's answer stands
            }

            return $due === null ? $waiting : max($waiting ?? 0, $due);
        }

        return null;
    }

    /**
     * Not the framework's `creationTimeOfOldestPendingJob`, which counts from creation: a job delayed for a week would look a week old the moment it is due. The first waiting job's creation time (`createdAt`, or
     * Horizon's `pushedAt`) plus its `delay`. A job tried before, one with no time (plain Redis on Laravel 11) and one with no `delay` key at all (older Horizon does not say) give nothing; a `delay` that is there
     * and null is zero.
     */
    private function redisAge(RedisQueue $queue, string $name): ?int
    {
        $payload = $queue->getConnection()->lindex($queue->getQueue($name), 0);
        if (! is_string($payload) || $payload === '') {
            return 0;
        }
        $data = json_decode($payload, true);
        if (! is_array($data) || (int) ($data['attempts'] ?? 0) > 0 || ! array_key_exists('delay', $data)) {
            return null;
        }
        $at = $data['pushedAt'] ?? $data['createdAt'] ?? null;
        if (! is_numeric($at)) {
            return null;
        }

        return max(0, (int) floor(time() - ((float) $at + (is_numeric($data['delay']) ? (float) $data['delay'] : 0))));
    }

    /**
     * A delayed job whose time has come but that no worker has moved to the waiting list yet is still waiting: the first member of the delayed set, read alone, with its score (its due time). Null when nothing there is due.
     */
    private function redisDelayedDueAge(RedisQueue $queue, string $name): ?int
    {
        $first = $queue->getConnection()->zrange($queue->getQueue($name).':delayed', 0, 0, ['withscores' => true]);
        if (! is_array($first) || $first === []) {
            return null;
        }
        $due = (float) array_values($first)[0];

        return $due > 0 && $due <= time() ? max(0, (int) floor(time() - $due)) : null;
    }

    /** @param  callable(): void  $read */
    private function quietly(callable $read): void
    {
        try {
            $read();
        } catch (Throwable) {
            // this reading only
        }
    }
}
