<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RunResq\Sensor\Checks\CheckRunner;
use RunResq\Sensor\Checks\DataChecks;
use RunResq\Sensor\Checks\ReadOnlySession;
use Throwable;

/**
 * Runs ONE data check by its name and prints its count as JSON. Run only by {@see ChecksCommand} in a child process that is stopped after a time limit; if that parent is itself killed this ends too. It takes the check's name and
 * nothing else: only a check the install declares is run. The database session is read only and limited before the check's first query, and the transaction is always rolled back.
 */
final class CheckRunCommand extends Command
{
    protected $signature = 'runresq-sensor:check-run {name}';

    protected $description = 'Run one data check for the RunRESQ sensor (run by runresq-sensor:checks)';

    protected $hidden = true;

    public function handle(DataChecks $checks): int
    {
        $db = null;
        try {
            if (function_exists('pcntl_alarm')) {
                pcntl_async_signals(true);
                pcntl_alarm(CheckRunner::SECONDS + 3);
            }
            $check = $checks->discover()[(string) $this->argument('name')] ?? null;
            if ($check === null) {
                return self::FAILURE;
            }
            $db = DB::connection();
            if (! ReadOnlySession::begin($db)) {
                return self::FAILURE;
            }
            $count = $check->count();
            ReadOnlySession::end($db);
            if ($count < 0) {
                return self::FAILURE;
            }
            $this->output->write(CheckRunner::MARKER.json_encode(['count' => $count]));

            return self::SUCCESS;
        } catch (Throwable) {
            return self::FAILURE;
        } finally {
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(0); // the check is over: the stop it set must not fire later in whatever called this
            }
            if ($db !== null) {
                try {
                    ReadOnlySession::end($db);
                } catch (Throwable) {
                    // the process ends and the connection with it
                }
            }
        }
    }
}
