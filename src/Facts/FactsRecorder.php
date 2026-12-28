<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Closure;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Health\StoreAlarm;
use Throwable;

/**
 * The facts listeners' ONE write: append one JSON line to the file of the current 5-minute window and kind (`q` slow query, `h` outside host call, `j` scheduled job). Same idiom as the request recorder: no read, no lock,
 * files named by SLOT so there are never more than SLOTS per kind, a file past MAX_FILE_BYTES takes no more lines (counted), and with no drain for STALE_SECONDS (no scheduler) it records nothing (counted).
 * The line holds only what {@see FactsSchema} allows (the caller builds it from already-safe values); the aggregator re-validates every line it reads.
 */
final class FactsRecorder
{
    public const WINDOW_SECONDS = 300;

    public const SLOTS = 14;

    public const MAX_FILE_BYTES = 1_048_576;

    public const STALE_SECONDS = 7200;

    /** A window older than this is deleted unread. */
    public const MAX_AGE_SECONDS = 3600;

    public const CLOSE_GRACE_SECONDS = 30;

    public const MARKER = '.drained';

    public const DROPPED = 'facts_dropped';

    public const KINDS = ['q', 'h', 'j'];

    /** A rollover another process holds is waited for this many times this long (about 5 ms), never longer. */
    private const ROLLOVER_TRIES = 20;

    private const ROLLOVER_PAUSE_MICROSECONDS = 250;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $dir, private readonly Counter $counter, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public static function windowOf(float $at): int
    {
        return (int) (floor($at / self::WINDOW_SECONDS) * self::WINDOW_SECONDS);
    }

    public function drained(float $at): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
            return;
        }
        $marker = $this->dir.'/'.self::MARKER;
        // Only a file's owner may set its time: a marker that a deploy gave to another user is replaced by our own.
        if (! @touch($marker, (int) $at) && @unlink($marker)) {
            @touch($marker, (int) $at);
        }
    }

    /** Facts are off: nothing of theirs stays on the client's disk (window files, the marker, the pending document and the support memory). */
    public function purge(string ...$also): void
    {
        foreach (is_dir($this->dir) ? (@scandir($this->dir) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($this->dir.'/'.$name)) {
                @unlink($this->dir.'/'.$name);
            }
        }
        @rmdir($this->dir);
        foreach ($also as $file) {
            @unlink($file);
        }
    }

    /** @param  array<string, int|string|null>  $row */
    public function record(string $kind, array $row): bool
    {
        try {
            if (! in_array($kind, self::KINDS, true)) {
                return false;
            }
            $now = ($this->clock)();
            $drained = @filemtime($this->dir.'/'.self::MARKER);
            if ($drained === false) {
                $this->drained($now);
            } elseif ($now - $drained > self::STALE_SECONDS) {
                $this->counter->increment(self::DROPPED);

                return false;
            }
            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            $start = self::windowOf($now);
            $file = $this->dir.'/'.$kind.'-'.(intdiv($start, self::WINDOW_SECONDS) % self::SLOTS).'.log';
            clearstatcache(true, $file);
            $stat = @stat($file);
            if ($stat !== false && $stat['mtime'] >= $start) {
                if ($stat['size'] >= self::MAX_FILE_BYTES) {
                    $this->counter->increment(self::DROPPED);

                    return false;
                }
                if (@file_put_contents($file, $line, FILE_APPEND) !== false) {
                    return true;
                }
            }
            if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
                StoreAlarm::writeFailed($this->dir);

                return false;
            }
            $begun = $this->beginWindow($file, $start, $line);
            if ($begun === null) {
                $this->counter->increment(self::DROPPED);

                return false;
            }
            if (! $begun) {
                StoreAlarm::writeFailed($this->dir);
            }

            return $begun;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Processes that all met no file of this window used to write it one after another, each wiping the lines of the one before. As in the request recorder: only this step takes the lock and looks
     * again; a window already begun is appended to, a new one is written whole beside the slot and renamed over it. A request never waits on a holder: it tries, looks a few times, and gives the line up.
     *
     * @return bool|null null = the lock stayed held, the line is dropped
     */
    private function beginWindow(string $file, int $start, string $line): ?bool
    {
        // flock() takes a read handle too: a lock file another user (the scheduler's) made still locks.
        $lock = @fopen($this->dir.'/.rollover.lock', 'c') ?: @fopen($this->dir.'/.rollover.lock', 'r');
        $header = "#{$start}\n";
        try {
            for ($try = 0; ; $try++) {
                $wouldBlock = 0;
                // A folder that cannot lock (some network disks) goes on without: a collision may lose lines there, as it always did, but not every line.
                $mine = $lock === false || flock($lock, LOCK_EX | LOCK_NB, $wouldBlock) || $wouldBlock !== 1;
                clearstatcache(true, $file);
                $stat = @stat($file);
                // The header too: the file's time comes from a coarser clock and can be dated just before the window it was begun in.
                if ($stat !== false && ($stat['mtime'] >= $start || @file_get_contents($file, false, null, 0, strlen($header)) === $header)) {
                    return @file_put_contents($file, $line, FILE_APPEND) !== false;
                }
                if ($mine) {
                    break;
                }
                if ($try >= self::ROLLOVER_TRIES) {
                    return null;
                }
                usleep(self::ROLLOVER_PAUSE_MICROSECONDS);
            }
            $tmp = $file.'.new';

            return @file_put_contents($tmp, $header.$line) !== false && @rename($tmp, $file);
        } finally {
            if ($lock !== false) {
                fclose($lock);
            }
        }
    }
}
