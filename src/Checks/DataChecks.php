<?php

declare(strict_types=1);

namespace RunResq\Sensor\Checks;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use RunResq\Sensor\Contracts\DataCheck;
use RunResq\Sensor\Metrics\MetricBatchSchema;
use Throwable;

/**
 * The app's data checks: which there are, how often each runs, and what each said last. The classes are found in `app/DataChecks` or listed under `checks.classes`; each must implement {@see DataCheck}, be built without
 * arguments and give a name the shared schema accepts. At most {@see MetricBatchSchema::MAX_CHECKS}; a repeated name is kept once. The state (`checks-state.json`) holds, per name, the interval, the last run (outcome, time,
 * duration, the count of an ok run) and the time that run was put in a batch: `checks` rides on the metrics batch (see {@see self::block()}) and says what is declared every time, and a run once.
 */
final class DataChecks
{
    public const DAILY = 1440;

    public const HOURLY = 60;

    /** An empty block is sent for this long after the last check went away, so the hub learns it (a lost batch is covered by the next). */
    private const EMPTY_SECONDS = 26 * 3600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  list<string>  $classes  the classes the install lists
     * @param  list<string>  $hourly  the names that run every hour instead of every day
     */
    public function __construct(
        private readonly Application $app,
        private readonly string $statePath,
        private readonly array $classes = [],
        private readonly array $hourly = [],
        private readonly ?string $directory = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** @return array<string, DataCheck> name => check, in name order */
    public function discover(): array
    {
        $found = [];
        foreach ($this->classNames() as $class) {
            try {
                if (! class_exists($class) || ! is_subclass_of($class, DataCheck::class)) {
                    continue;
                }
                $check = new $class;
                $name = $check->name();
                if (MetricBatchSchema::businessName($name) && ! isset($found[$name]) && count($found) < MetricBatchSchema::MAX_CHECKS) {
                    $found[$name] = $check;
                }
            } catch (Throwable) {
                // a check that cannot even be built is not declared
            }
        }
        ksort($found);

        return $found;
    }

    public function every(string $name): int
    {
        return in_array($name, $this->hourly, true) ? self::HOURLY : self::DAILY;
    }

    /** @return list<string> */
    private function classNames(): array
    {
        $out = array_values(array_filter($this->classes, 'is_string'));
        $dir = $this->directory ?? $this->app->basePath('app/DataChecks');
        if (is_dir($dir)) {
            foreach (glob($dir.'/*.php') ?: [] as $file) {
                $out[] = $this->app->getNamespace().'DataChecks\\'.basename($file, '.php');
            }
        }

        return array_values(array_unique($out));
    }

    public function lockPath(): string
    {
        return $this->statePath.'.lock';
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $raw = is_file($this->statePath) ? @file_get_contents($this->statePath) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param  array<string, mixed>  $state */
    public function save(array $state): void
    {
        $dir = dirname($this->statePath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $tmp = $this->statePath.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($state)) !== false) {
            @rename($tmp, $this->statePath);
        }
    }

    /**
     * Declares what was found (the names and intervals) and keeps the runs of those still declared. Run by the checks command before it runs anything.
     *
     * @param  array<string, DataCheck>  $found
     * @return array<string, mixed> the state saved
     */
    public function declare(array $found): array
    {
        return $this->locked(fn (): array => $this->declareNow($found));
    }

    /** @param  array<string, DataCheck>  $found  @return array<string, mixed> */
    private function declareNow(array $found): array
    {
        $state = $this->state();
        $now = (int) ($this->clock)();
        $before = is_array($state['declared'] ?? null) ? $state['declared'] : [];
        $declared = [];
        foreach (array_keys($found) as $name) {
            $declared[$name] = $this->every($name);
        }
        $runs = array_intersect_key(is_array($state['runs'] ?? null) ? $state['runs'] : [], $declared);
        $emptySince = $declared !== [] ? null : (is_int($state['empty_since'] ?? null) ? $state['empty_since'] : ($before !== [] ? $now : null));
        $state = ['checked_at' => $now, 'declared' => $declared, 'runs' => $runs, 'empty_since' => $emptySince];
        $this->save($state);

        return $state;
    }

    /** Keeps one run. Reads the state again first: the sampler may have marked a run reported meanwhile. @param  array{outcome: string, ran_at: int, duration_ms: int, count: int|null}  $run */
    public function record(string $name, array $run): void
    {
        $this->locked(function () use ($name, $run): void {
            $this->recordNow($name, $run);
        });
    }

    /** @param  array{outcome: string, ran_at: int, duration_ms: int, count: int|null}  $run */
    private function recordNow(string $name, array $run): void
    {
        $state = $this->state();
        if (! isset($state['declared'][$name])) {
            return;
        }
        $state['runs'][$name] = $run + ['reported_at' => null];
        $this->save($state);
    }

    /**
     * The `checks` block of the next metrics batch, or null when there is nothing to say (the checks never ran here, or none was declared for a day). Every declared check is listed with its interval; a run not yet sent is
     * added once. Marks what it returned as sent.
     *
     * @return list<array<string, mixed>>|null
     */
    public function block(): ?array
    {
        return $this->locked(fn (): ?array => $this->blockNow());
    }

    /**
     * The block while the checks are switched off: whatever was declared is withdrawn (declared nothing from now), so the empty block goes out for a day and the hub retires the checks' monitors instead of warning for ever
     * that they do not run. Null when nothing was ever declared.
     *
     * @return list<array<string, mixed>>|null
     */
    public function withdraw(): ?array
    {
        return $this->locked(function (): ?array {
            $state = $this->state();
            if (! isset($state['checked_at'])) {
                return null;
            }
            if (($state['declared'] ?? []) !== []) {
                $this->declareNow([]);
            }

            return $this->blockNow();
        });
    }

    /**
     * The state file is read, changed and written by the sampler (every minute, in the host's workers) and by the checks command (hourly) at once: one at a time, or a run would be lost.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    private function locked(Closure $fn): mixed
    {
        $dir = dirname($this->statePath);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return $fn();
        }
        $handle = @fopen($this->lockPath(), 'c');
        if ($handle === false) {
            return $fn();
        }
        flock($handle, LOCK_EX);
        try {
            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<array<string, mixed>>|null */
    private function blockNow(): ?array
    {
        $state = $this->state();
        if (! isset($state['checked_at']) || ! is_array($state['declared'] ?? null)) {
            return null;
        }
        $declared = $state['declared'];
        if ($declared === []) {
            $since = $state['empty_since'] ?? null;

            return is_int($since) && ($this->clock)() - $since < self::EMPTY_SECONDS ? [] : null;
        }
        $runs = is_array($state['runs'] ?? null) ? $state['runs'] : [];
        $block = [];
        foreach ($declared as $name => $every) {
            $row = ['name' => (string) $name, 'every_minutes' => (int) $every];
            $run = $runs[$name] ?? null;
            if (is_array($run) && isset($run['ran_at']) && ($run['reported_at'] ?? null) !== $run['ran_at']) {
                $row['outcome'] = (string) $run['outcome'];
                $row['ran_at'] = gmdate('Y-m-d\TH:i:s', (int) $run['ran_at']).'Z';
                $row['duration_ms'] = (int) $run['duration_ms'];
                if ($run['outcome'] === 'ok' && is_int($run['count'] ?? null)) {
                    $row['count'] = $run['count'];
                }
            }
            $block[] = $row;
        }

        return $block;
    }

    /**
     * Marks the runs of a block as sent, once the batch that carries it is queued: a batch the schema refuses or the buffer drops leaves them to go out again. A run is only marked when it is still the one in the block.
     *
     * @param  list<array<string, mixed>>  $block
     */
    public function markSent(array $block): void
    {
        $this->locked(function () use ($block): void {
            $state = $this->state();
            $changed = false;
            foreach ($block as $row) {
                $name = $row['name'] ?? null;
                $run = is_string($name) ? ($state['runs'][$name] ?? null) : null;
                if (is_array($run) && isset($run['ran_at'], $row['ran_at']) && gmdate('Y-m-d\TH:i:s', (int) $run['ran_at']).'Z' === $row['ran_at'] && ($run['reported_at'] ?? null) !== $run['ran_at']) {
                    $state['runs'][$name]['reported_at'] = $run['ran_at'];
                    $changed = true;
                }
            }
            if ($changed) {
                $this->save($state);
            }
        });
    }
}
