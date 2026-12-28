<?php

declare(strict_types=1);

namespace RunResq\Sensor;

use Illuminate\Container\Container;
use RunResq\Sensor\Business\BusinessReporter;
use Throwable;

/**
 * What the app calls (features plan part 1): `RunResq::heartbeat('import.nightly')` when a job that must run has run, `RunResq::count('orders.created')` for each event worth counting. Both names are declared in config
 * `runresq-sensor.business`; a name that is not declared is ignored with one log line. Neither call ever throws or waits for long, and neither touches the app's database.
 */
final class RunResq
{
    public static function heartbeat(string $name): void
    {
        self::reporter()?->heartbeat($name);
    }

    public static function count(string $name, int $amount = 1): void
    {
        self::reporter()?->count($name, $amount);
    }

    private static function reporter(): ?BusinessReporter
    {
        try {
            return Container::getInstance()->make(BusinessReporter::class);
        } catch (Throwable) {
            return null;
        }
    }
}
