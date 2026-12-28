<?php

declare(strict_types=1);

namespace RunResq\Sensor\Buffer;

use Closure;

/**
 * The retry schedule: the base starts at 30 seconds, doubles and is capped at 5 minutes; jitter of up to
 * 20 % of the base is added on top, so a delay lies in [base, base x 1.2] and a capped delay reaches 360 seconds. The
 * random source is injected so a test can pin both ends of the range.
 */
final class Backoff
{
    public const START_SECONDS = 30;

    public const CAP_SECONDS = 300;

    public const JITTER = 0.2;

    /** How long something a stranger refused waits before it is tried again, alone: longer the older it is, from a minute to an hour. */
    public static function aside(float $ageSeconds): float
    {
        return max(60.0, min($ageSeconds, 3600.0));
    }

    /** @return int the base delay in seconds before attempt number $attempt (1 is the first retry) */
    public static function base(int $attempt): int
    {
        $doublings = max(0, min($attempt - 1, 16));

        return min(self::START_SECONDS * (2 ** $doublings), self::CAP_SECONDS);
    }

    /**
     * @param  Closure(): float|null  $random  a float in [0, 1]; `mt_rand` by default
     * @return float seconds, in [base, base x 1.2]
     */
    public static function delay(int $attempt, ?Closure $random = null): float
    {
        $random ??= fn (): float => mt_rand() / mt_getrandmax();
        $base = self::base($attempt);

        return $base * (1 + self::JITTER * max(0.0, min(1.0, $random())));
    }
}
