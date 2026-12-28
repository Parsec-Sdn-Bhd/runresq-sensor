<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use Closure;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Health\StoreAlarm;

/**
 * the request path's ONE write. It APPENDS one short line (`route TAB class TAB bucket`) to the file of the current 5-minute window: no batch, no read of the file, no scan of anything,
 * no lock (a line under PIPE_BUF is appended whole). It touches neither the event ring nor the metric queue; the aggregator ({@see RequestAggregator}) folds closed windows later, off the request path.
 *
 * The client's TOTAL disk use is bounded two ways. (c) With no drain for {@see self::STALE_SECONDS} (no scheduler on the client) `record` does nothing: one stat of the marker `.drained` that
 * {@see RequestAggregator::drain} touches, and the drop is counted. (a) The files are named by SLOT, `(start / 300) % SLOTS`, so there are never more than SLOTS of them; the first line of a file is `#<start>`,
 * and a window that finds its slot's file older than the window truncates it (the old window is lost, never grown into).
 *
 * The client's disk is protected: a window file holds at most {@see self::MAX_FILE_BYTES}; past it the line is NOT appended and `requests_dropped` is counted (one stat, no read). The route is the router's TEMPLATE,
 * never the path; the line holds a bucket index, not the duration.
 */
final class RequestRecorder
{
    public const WINDOW_SECONDS = 300;

    /** Chosen: about 330,000 lines of 25 bytes, a little over 1,000 requests a second for one window. */
    public const MAX_FILE_BYTES = 8 * 1024 * 1024;

    public const DROPPED = 'requests_dropped';

    /** No drain for this long and the request path stops writing: two hours, equal to the sensor's own batch life (a test pins the equality; this file may not name the queue). */
    public const STALE_SECONDS = 7200;

    /** A window is closed once its end plus this has passed; the aggregator folds only closed windows. */
    public const CLOSE_GRACE_SECONDS = 30;

    /** The slot count: the stale life plus the drain grace plus one window, rounded up, plus one. A window's file is never reused before it could have been folded. */
    public const SLOTS = (self::STALE_SECONDS + self::CLOSE_GRACE_SECONDS + self::WINDOW_SECONDS - (self::STALE_SECONDS + self::CLOSE_GRACE_SECONDS + self::WINDOW_SECONDS) % self::WINDOW_SECONDS) / self::WINDOW_SECONDS + 1;

    public const MARKER = '.drained';

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** How often, and how long apart, a request looks again while another begins the window: some 5 to 8 ms in all (a sleep takes longer than asked), then its line is dropped. */
    private const ROLLOVER_TRIES = 20;

    private const ROLLOVER_PAUSE_MICROSECONDS = 250;

    public function __construct(private readonly string $dir, private readonly Counter $counter, ?Closure $clock = null, private readonly int $maxFileBytes = self::MAX_FILE_BYTES)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    public static function windowOf(float $at): int
    {
        return (int) (floor($at / self::WINDOW_SECONDS) * self::WINDOW_SECONDS);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public static function slotOf(int $start): int
    {
        return intdiv($start, self::WINDOW_SECONDS) % self::SLOTS;
    }

    /** The scheduled drain's mark that it is alive (its own clock, so a test clock holds). */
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

    /** @return bool whether the line was appended */
    public function record(string $route, string $class, int $durationMs): bool
    {
        $now = ($this->clock)();
        $marker = $this->dir.'/'.self::MARKER;
        $drained = @filemtime($marker);
        if ($drained === false) {
            $this->drained($now); // the first request starts the two hours
        } elseif ($now - $drained > self::STALE_SECONDS) {
            $this->counter->increment(self::DROPPED);

            return false;
        }
        $start = self::windowOf($now);
        $file = $this->dir.'/'.self::slotOf($start).'.log';
        clearstatcache(true, $file);
        $stat = @stat($file);
        $line = $route."\t".$class."\t".RequestBuckets::indexOf($durationMs)."\n";
        if ($stat !== false && $stat['mtime'] >= $start) {
            if ($stat['size'] >= $this->maxFileBytes) {
                $this->counter->increment(self::DROPPED);

                return false;
            }
            if (@file_put_contents($file, $line, FILE_APPEND) !== false) {
                return true;
            }
        }

        // No file, or the slot still holds a window from before this one: begin it afresh, header first.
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
            StoreAlarm::writeFailed($this->dir); // the one fixed line an hour, never a request's problem
        }

        return $begun;
    }

    /**
     * W7-5 PK-10: requests that all find the slot stale used to truncate it one after another, each wiping the lines of the one before. The rollover (and only the rollover) takes an
     * exclusive lock and looks again: if another request has already begun this window the line is appended to it; otherwise the new window is written whole to a side file and renamed over
     * the slot, so an appender never sees a truncated file with its header not yet written.
     *
     * A request never WAITS for that lock (a holder that hangs would hang every request): it tries without blocking, looks a few times whether the window has been begun, and then gives the line up.
     *
     * @return bool|null null = the lock stayed held, the line is dropped
     */
    private function beginWindow(string $file, int $start, string $line): ?bool
    {
        $lock = @fopen($this->dir.'/.rollover.lock', 'c');
        try {
            for ($try = 0; ; $try++) {
                $wouldBlock = 0;
                // A folder that cannot lock goes on without one: a collision may cost a line there, never every line.
                $mine = $lock === false || flock($lock, LOCK_EX | LOCK_NB, $wouldBlock) || $wouldBlock !== 1;
                clearstatcache(true, $file);
                $stat = @stat($file);
                if ($stat !== false && $stat['mtime'] >= $start) {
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

            return @file_put_contents($tmp, "#{$start}\n".$line) !== false && @rename($tmp, $file);
        } finally {
            if ($lock !== false) {
                fclose($lock);
            }
        }
    }
}
