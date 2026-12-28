<?php

declare(strict_types=1);

namespace RunResq\Sensor\Business;

use RunResq\Sensor\Metrics\MetricBatchSchema;
use Throwable;

/**
 * This server's own record of its business activity: the newest time each heartbeat name was beaten and the amount each count name has gathered since the last saved batch. Two small JSON files under one lock file
 * (`flock`, waited for at most {@see self::WAIT_MS} milliseconds): a request never waits longer, and a lock not got means that one beat or count is not recorded (a heartbeat comes again, a count is a little low),
 * never an error in the host. No database, no cache and no network: files in the sensor's own storage folder. A count leaves the file only when a batch takes it ({@see self::take()}); it comes back with {@see self::restore()}
 * when that batch is not saved, so it is reset only when a saved batch holds it.
 */
final class BusinessStore
{
    public const WAIT_MS = 50;

    public function __construct(private readonly string $dir) {}

    public function beat(string $name, float $at): void
    {
        $this->locked(function () use ($name, $at): void {
            $beats = $this->read('heartbeats');
            $beats[$name] = max($at, (float) ($beats[$name] ?? 0));
            $this->write('heartbeats', $beats);
        });
    }

    public function add(string $name, int $amount): void
    {
        $this->locked(function () use ($name, $amount): void {
            $counts = $this->read('counts');
            $counts[$name] = self::sum((int) ($counts[$name] ?? 0), $amount);
            $this->write('counts', $counts);
        });
    }

    /**
     * The batch's view: the heartbeat times of the declared names, and the amounts of the declared counts, which are MOVED out of the file. Names no longer declared are forgotten.
     *
     * @param  list<string>  $heartbeatNames
     * @param  list<string>  $countNames
     * @return array{beats: array<string, float>, counts: array<string, int>}|null null when the lock was not got
     */
    public function take(array $heartbeatNames, array $countNames): ?array
    {
        return $this->locked(function () use ($heartbeatNames, $countNames): array {
            $beats = array_intersect_key($this->read('heartbeats'), array_flip($heartbeatNames));
            $held = $this->read('counts');
            $taken = [];
            $left = [];
            foreach ($countNames as $name) {
                // One batch holds at most what the schema takes: the rest stays for the next one, so a huge count can never wedge the block (and the heartbeats in it).
                $have = max(0, (int) ($held[$name] ?? 0));
                $taken[$name] = min($have, MetricBatchSchema::MAX_COUNT);
                $left[$name] = $have - $taken[$name];
            }
            $this->write('heartbeats', $beats);
            $this->write('counts', $left);

            return ['beats' => array_map('floatval', $beats), 'counts' => $taken];
        });
    }

    /** @param  array<string, int>  $counts  amounts a batch took and could not keep: they go back on top of what gathered meanwhile */
    public function restore(array $counts): void
    {
        $this->locked(function () use ($counts): void {
            $held = $this->read('counts');
            foreach ($counts as $name => $amount) {
                $held[$name] = self::sum((int) ($held[$name] ?? 0), $amount);
            }
            $this->write('counts', $held);
        });
    }

    private static function sum(int $held, int $amount): int
    {
        return $held > PHP_INT_MAX - $amount ? PHP_INT_MAX : $held + $amount;
    }

    /** @param  callable(): mixed  $do */
    private function locked(callable $do): mixed
    {
        try {
            if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
                return null;
            }
            $lock = @fopen($this->dir.'/business.lock', 'c');
            if ($lock === false) {
                return null;
            }
            try {
                $deadline = microtime(true) + self::WAIT_MS / 1000;
                while (! flock($lock, LOCK_EX | LOCK_NB)) {
                    if (microtime(true) >= $deadline) {
                        return null;
                    }
                    usleep(2000);
                }

                return $do();
            } finally {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function read(string $file): array
    {
        $state = json_decode((string) @file_get_contents($this->dir.'/'.$file.'.json'), true);

        return is_array($state) ? $state : [];
    }

    /** @param  array<string, mixed>  $state */
    private function write(string $file, array $state): void
    {
        $path = $this->dir.'/'.$file.'.json';
        $tmp = $path.'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($state)) !== false) {
            @rename($tmp, $path);
        }
    }
}
