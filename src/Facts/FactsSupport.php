<?php

declare(strict_types=1);

namespace RunResq\Sensor\Facts;

use Closure;
use Throwable;

/**
 * Whether the hub takes the facts document, learned from its refusal (404 or 426 from an older hub, or any 4xx but 429): remembered for a day, then ONE document probes again. Also when the last document left, so a
 * quiet client still sends its versions once a day. State is one small file; every method is silent.
 */
final class FactsSupport
{
    public const REPROBE_SECONDS = 86_400;

    public const HEARTBEAT_SECONDS = 86_400;

    public const DAILY_RETRY_SECONDS = 3600;

    /** @var Closure(): float */
    private readonly Closure $clock;

    public function __construct(private readonly string $path, ?Closure $clock = null)
    {
        $this->clock = $clock ?? fn (): float => microtime(true);
    }

    /** A time in the state file that is ahead of the clock (a clock that jumped forward and came back, or a hand edit) counts as no time at all: the state heals itself. */
    private function past(string $key): ?float
    {
        $at = $this->state()[$key] ?? null;

        return is_numeric($at) && (float) $at <= ($this->clock)() ? (float) $at : null;
    }

    public function allowed(): bool
    {
        $at = $this->past('refused_at');

        return $at === null || ($this->clock)() - $at > self::REPROBE_SECONDS;
    }

    /** True when the daily part (packages, tables, database type) is due: none was accepted for a day, and the hour after a refusal of it has passed. */
    public function heartbeatDue(): bool
    {
        $retry = $this->state()['daily_retry_at'] ?? null; // a time AHEAD of the clock is the point here, not a fault (past() would call it none); one far ahead (a hand edit) is capped at an hour
        if (is_numeric($retry) && ($this->clock)() < (float) $retry && (float) $retry - ($this->clock)() <= self::DAILY_RETRY_SECONDS) {
            return false;
        }
        $at = $this->past('daily_at');

        return $at === null || ($this->clock)() - $at >= self::HEARTBEAT_SECONDS;
    }

    /** Ask nothing for $seconds (the shared halt rule has not spoken yet but the key was refused). */
    public function backoff(int $seconds): void
    {
        $this->write(['refused_at' => ($this->clock)() - self::REPROBE_SECONDS + $seconds]);
    }

    public function refused(): void
    {
        $this->write(['refused_at' => ($this->clock)()]);
    }

    /** True after the first call: the one local warning is said once a day. */
    public function warned(): bool
    {
        $at = $this->past('warned_at');
        if ($at !== null && ($this->clock)() - $at < 86_400) {
            return true;
        }
        $this->write(['warned_at' => ($this->clock)()]);

        return false;
    }

    /** The hub refused the daily part: it is not tried again for an hour. */
    public function dailyRefused(): void
    {
        $this->write(['daily_retry_at' => ($this->clock)() + self::DAILY_RETRY_SECONDS]);
    }

    /**
     * @param  list<string>|null  $health  the codes the delivered document carried; null = it carried none, keep what was last told
     * @param  bool  $daily  the document carried the daily part: only then does the daily clock restart (a busy app sends a document every five minutes and must still send its packages every day)
     */
    public function sent(?array $health = null, bool $daily = false): void
    {
        $state = ['sent_at' => ($this->clock)(), 'refused_at' => null, 'health' => $health === null ? $this->lastHealth() : implode(',', $health)];
        if ($daily) {
            $state += ['daily_at' => ($this->clock)(), 'daily_retry_at' => null];
        }
        $this->write($state);
    }

    /** The health codes the hub was last told, comma-joined ('' = told it is healthy, null = never told). */
    public function lastHealth(): ?string
    {
        $h = $this->state()['health'] ?? null;

        return is_string($h) ? $h : null;
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $state = json_decode((string) @file_get_contents($this->path), true);

        return is_array($state) ? $state : [];
    }

    /** Merges into the file (a null value removes the key): one call never loses what another wrote. @param  array<string, mixed>  $changes */
    private function write(array $changes): void
    {
        try {
            $state = array_filter(array_merge($this->state(), $changes), fn (mixed $v): bool => $v !== null);
            $dir = dirname($this->path);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                return;
            }
            @file_put_contents($this->path, (string) json_encode($state));
        } catch (Throwable) {
            // Never into the host.
        }
    }
}
