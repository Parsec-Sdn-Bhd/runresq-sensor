<?php

declare(strict_types=1);

namespace RunResq\Sensor\Metrics;

use Throwable;

/**
 * Runs one short-lived child process with a hard time limit and returns what it wrote to its standard output, or null when it failed, wrote nothing usable or had to be stopped. A database that accepts a connection and
 * never answers cannot be bounded from inside PHP (the connect timeout and the statement caps do not cover it), so the extra connections are each read in a child that this class stops by its own process id once the limit
 * passes. Only the connection's NAME is handed over, as one argument: never its settings. Where `proc_open` is not available the reader says so ({@see self::available()}).
 */
final class ProcessReader
{
    public const SECONDS = 5;

    public const MARKER = "\n--runresq-db-read--\n";

    /** @param  list<string>  $command  the program and its fixed arguments; the name is appended */
    public function __construct(private readonly array $command, private readonly int $seconds = self::SECONDS) {}

    private static function nullDevice(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }

    public static function available(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }

    /** The JSON after the marker: whatever the app printed while it started comes before it. @return array<mixed>|null */
    private static function decode(string $out): ?array
    {
        $at = strrpos($out, self::MARKER);
        $decoded = $at === false ? null : json_decode(substr($out, $at + strlen(self::MARKER)), true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<mixed>|null the child's output, decoded from JSON */
    public function read(string $name): ?array
    {
        if (! self::available()) {
            return null;
        }
        $process = null;
        $pipes = [];
        try {
            $process = @proc_open([...$this->command, $name], [0 => ['file', self::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::nullDevice(), 'w']], $pipes);
            if (! is_resource($process)) {
                return null;
            }
            stream_set_blocking($pipes[1], false);
            $out = '';
            $deadline = microtime(true) + $this->seconds;
            while (microtime(true) < $deadline) {
                $out .= (string) stream_get_contents($pipes[1]);
                $status = proc_get_status($process);
                if (! $status['running']) {
                    $out .= (string) stream_get_contents($pipes[1]);
                    $code = $status['exitcode']; // from the same status that saw the end: proc_close returns -1 for it before PHP 8.3
                    proc_close($process);
                    $process = null;

                    return $code === 0 ? self::decode($out) : null;
                }
                usleep(20_000);
            }

            return null; // past the limit: stopped below
        } catch (Throwable) {
            return null;
        } finally {
            if (is_resource($process)) {
                @proc_terminate($process, 9); // this child only, by its own handle
                @proc_close($process);
            }
            if (isset($pipes[1]) && is_resource($pipes[1])) {
                @fclose($pipes[1]);
            }
        }
    }
}
