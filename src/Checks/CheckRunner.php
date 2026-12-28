<?php

declare(strict_types=1);

namespace RunResq\Sensor\Checks;

use RunResq\Sensor\Metrics\ProcessReader;
use Throwable;

/**
 * Runs ONE data check in a child process of its own and returns how it went: `ok` with the count, `failed` (the child threw, wrote nothing usable, or no child could be started: `proc_open` off, Windows), or `timed_out`
 * (still running at the limit, so stopped by its own process id). The server's own statement limit ({@see self::SESSION_SECONDS}) is set inside the child as well, so a query the child could not stop is stopped by
 * the database. Only the check's NAME is handed over, as one argument. The child's output is read after a marker (the app may print while it starts); a count is an integer, never text.
 */
final class CheckRunner
{
    /** The hard stop. */
    public const SECONDS = 30;

    /** The database's limit for a statement of the check, inside the hard stop. */
    public const SESSION_SECONDS = 25;

    /** The most of a child's output that is read: a count is a few bytes, anything past this is not a check's answer. */
    public const MAX_OUTPUT = 65536;

    public const MARKER = "\n--runresq-data-check--\n";

    /** @param  list<string>  $command  the program and its fixed arguments; the name is appended */
    public function __construct(private readonly array $command, private readonly int $seconds = self::SECONDS) {}

    public static function available(): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && ProcessReader::available();
    }

    /** @return array{outcome: string, duration_ms: int, count: int|null} */
    public function run(string $name): array
    {
        $started = microtime(true);
        $ms = fn (): int => (int) round((microtime(true) - $started) * 1000);
        if (! self::available()) {
            return ['outcome' => 'failed', 'duration_ms' => 0, 'count' => null];
        }
        $null = '/dev/null';
        $process = null;
        $pipes = [];
        try {
            $process = @proc_open([...$this->command, $name], [0 => ['file', $null, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes);
            if (! is_resource($process)) {
                return ['outcome' => 'failed', 'duration_ms' => $ms(), 'count' => null];
            }
            stream_set_blocking($pipes[1], false);
            $out = '';
            $deadline = $started + $this->seconds;
            while (microtime(true) < $deadline) {
                $out .= (string) stream_get_contents($pipes[1], self::MAX_OUTPUT + 1 - strlen($out));
                if (strlen($out) > self::MAX_OUTPUT) {
                    return ['outcome' => 'failed', 'duration_ms' => $ms(), 'count' => null]; // the child is stopped below
                }
                $status = proc_get_status($process);
                if (! $status['running']) {
                    $out .= (string) stream_get_contents($pipes[1], self::MAX_OUTPUT + 1 - strlen($out));
                    $code = $status['exitcode'];
                    proc_close($process);
                    $process = null;
                    $count = $code === 0 && strlen($out) <= self::MAX_OUTPUT ? self::count($out) : null;

                    return ['outcome' => $count === null ? 'failed' : 'ok', 'duration_ms' => $ms(), 'count' => $count];
                }
                usleep(20_000);
            }

            return ['outcome' => 'timed_out', 'duration_ms' => $ms(), 'count' => null]; // stopped below
        } catch (Throwable) {
            return ['outcome' => 'failed', 'duration_ms' => $ms(), 'count' => null];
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

    private static function count(string $out): ?int
    {
        $at = strrpos($out, self::MARKER);
        $decoded = $at === false ? null : json_decode(substr($out, $at + strlen(self::MARKER)), true);
        $count = is_array($decoded) ? ($decoded['count'] ?? null) : null;

        return is_int($count) && $count >= 0 ? $count : null;
    }
}
