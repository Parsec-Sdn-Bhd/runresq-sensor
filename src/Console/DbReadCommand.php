<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use RunResq\Sensor\Metrics\ExtraDatabases;
use RunResq\Sensor\Metrics\ProcessReader;
use Throwable;

/**
 * Reads ONE extra database connection by its name and prints the readings as JSON. Run only by the sampler, in a child process it stops after a few seconds: a database that accepts a connection and never answers
 * would otherwise hold the sampler for good. It takes the connection's name and nothing else; the settings are the app's own, read here.
 */
final class DbReadCommand extends Command
{
    protected $signature = 'runresq-sensor:db-read {connection}';

    protected $description = 'Read one extra database connection for the RunRESQ sensor (run by the sampler)';

    protected $hidden = true;

    public function handle(): int
    {
        try {
            if (function_exists('pcntl_alarm')) {
                pcntl_async_signals(true);
                pcntl_alarm(ProcessReader::SECONDS + 3); // if the sampler that started this was itself killed, this ends too
            }
            $name = (string) $this->argument('connection');
            if (! in_array($name, ExtraDatabases::names(config('runresq-sensor.metrics.db_connections'), $this->laravel['config']), true)) {
                return self::FAILURE; // only a connection the install names
            }
            $this->output->write(ProcessReader::MARKER.json_encode(['rows' => ExtraDatabases::readOne($this->laravel['config'], $name, (bool) $this->laravel->make('runresq-sensor.db-stats-support')->allowed(), $this->laravel->storagePath('runresq-sensor/db-size.json'))]));

            return self::SUCCESS;
        } catch (Throwable) {
            return self::FAILURE;
        }
    }
}
