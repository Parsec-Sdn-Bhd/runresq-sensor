<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use RunResq\Sensor\Checks\CheckRunner;
use RunResq\Sensor\Checks\DataChecks;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * Declares the app's data checks and runs the ones that are due, each in a child process of its own ({@see CheckRunner}). Scheduled hourly, at a minute of this server's own; a check is due when it never ran or its
 * interval (a day, or an hour for the names the install lists under `checks.hourly`) has passed, and at most {@see self::PER_RUN} run in one go, the oldest first, so a first start with many checks spreads over hours
 * instead of one burst. `--all` runs every check now (to try them). Whatever one check does, the others still run; the command never throws into the host.
 */
final class ChecksCommand extends Command
{
    /** At most this many checks in one run. */
    public const PER_RUN = 4;

    protected $signature = 'runresq-sensor:checks {--all : Run every check now, due or not}';

    protected $description = 'Run the data checks that are due for the RunRESQ sensor';

    public function handle(DataChecks $checks): int
    {
        try {
            $found = $checks->discover();
            $state = $checks->declare($found);
            $now = time();
            $due = [];
            foreach (array_keys($found) as $name) {
                $ran = $state['runs'][$name]['ran_at'] ?? null;
                $every = $checks->every($name) * 60;
                // Five minutes of tolerance: an hourly schedule that ticks a little early must not skip a whole hour.
                if ($this->option('all') || ! is_int($ran) || $now - $ran >= $every - 300) {
                    $due[$name] = is_int($ran) ? $ran : 0;
                }
            }
            asort($due);
            $runner = new CheckRunner([(string) (new PhpExecutableFinder)->find(), $this->laravel->basePath('artisan'), 'runresq-sensor:check-run']);
            foreach (array_slice(array_keys($due), 0, $this->option('all') ? count($due) : self::PER_RUN) as $name) {
                $result = $runner->run($name);
                $checks->record($name, ['outcome' => $result['outcome'], 'ran_at' => time(), 'duration_ms' => $result['duration_ms'], 'count' => $result['count']]);
                $this->line($name.': '.$result['outcome'].($result['count'] === null ? '' : ' ('.$result['count'].')'));
            }
        } catch (Throwable) {
            // Never into the host.
        }

        return self::SUCCESS;
    }
}
