<?php

declare(strict_types=1);

namespace RunResq\Sensor;

/** The sensor package's identity, carried on every captured event. */
final class Sensor
{
    public const VERSION = '0.5.0';

    /**
     * Whether an error event from $environment is sent: it is one of $configured (a comma list, or a list), compared trimmed and case-folded. Unset, or a list with no name in it, sends from every environment (the hub decides).
     */
    public static function reportsFrom(string $environment, mixed $configured): bool
    {
        $list = is_array($configured) ? $configured : explode(',', is_string($configured) ? $configured : '');
        $names = array_values(array_filter(array_map(fn (mixed $n): string => is_string($n) ? strtolower(trim($n)) : '', $list), fn (string $n): bool => $n !== ''));

        return $names === [] || in_array(strtolower(trim($environment)), $names, true);
    }
}
