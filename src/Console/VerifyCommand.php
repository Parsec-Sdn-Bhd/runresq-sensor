<?php

declare(strict_types=1);

namespace RunResq\Sensor\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RunResq\Sensor\Contracts\HandshakeTransport;
use RunResq\Sensor\Contracts\Transport;
use RunResq\Sensor\Health\StoreHealth;
use RunResq\Sensor\Metrics\ExtraDatabases;
use RunResq\Sensor\Release\CommitReader;
use RunResq\Sensor\Sensor;
use RunResq\Sensor\Transport\AppAddress;
use RunResq\Sensor\Transport\Result;
use Throwable;

/**
 * `runresq-sensor:verify`: run once after setting the env keys. It says hello to the hub (the handshake) and then sends ONE test event, directly and not through the buffer, so the hub's onboarding
 * Verify step can complete (it needs the test event to arrive after the handshake). It prints status lines only: never the key, never the endpoint. Exit code 1, with a plain reason, when a step fails.
 * It also WARNS (exit code unchanged) when the Laravel scheduler has not run in {@see self::SCHEDULER_STALE_SECONDS} seconds: the test event proves the hub can be reached, not that readings will ever be sent, and without `schedule:run`
 * every minute the sensor never samples (CR-WALK3 #50). The scheduler's mark is the request-window drain, touched by `runresq-sensor:sample` each minute; it is not looked for when metrics are off.
 */
final class VerifyCommand extends Command
{
    /** The scheduler runs the sampler every minute: two minutes without its mark means it is not running. */
    public const SCHEDULER_STALE_SECONDS = 120;

    protected $signature = 'runresq-sensor:verify';

    protected $description = 'Handshake with the RunRESQ hub and send one event marked as a test (stored, never a ticket); run once after setting the env keys';

    public function handle(StoreHealth $health): int
    {
        try {
            if (! config('runresq-sensor.endpoint') || ! config('runresq-sensor.api_key')) {
                return $this->failed('RUNRESQ_ENDPOINT and RUNRESQ_API_KEY must both be set.');
            }
            $transport = $this->laravel->make(Transport::class);
            if (! $transport instanceof HandshakeTransport) {
                return $this->failed('The configured transport cannot do a handshake.');
            }

            $handshake = $transport->handshake(Sensor::VERSION, AppAddress::from(config('app.url')));
            if ($reason = $this->reason($handshake, 'handshake')) {
                return $this->failed($reason);
            }
            $this->info('Handshake accepted.');

            $sent = $transport->send(['sensor_version' => Sensor::VERSION, 'events' => [$this->testEvent()]]);
            if ($reason = $this->reason($sent, 'test event')) {
                return $this->failed($reason);
            }
            $rejected = $sent->body['data']['rejected'] ?? $sent->body['rejected'] ?? 0;
            if (is_numeric($rejected) && (int) $rejected > 0) {
                return $this->failed('The hub rejected the test event.');
            }
            $this->info('Test event accepted. Open the onboarding Verify step in the console.');
            $this->warnIfSchedulerIsIdle($health);
            $this->reportCommit();
            $this->reportExtraDatabases();

            return self::SUCCESS;
        } catch (Throwable) {
            return $this->failed('The verification could not finish.');
        }
    }

    /** Which commit the hub will be told (always printed when one is known, with the reminder to set it on every deploy), and a warning when the setting and the app's own `.git` disagree (the setting wins). */
    private function reportCommit(): void
    {
        $setting = config('runresq-sensor.release_commit');
        $commit = CommitReader::resolve($setting, $this->laravel->make('runresq-sensor.git-base'));
        if ($commit['source'] === 'setting' && $commit['git'] !== null && $commit['git'] !== $commit['setting']) {
            $this->warn('Warning: RUNRESQ_RELEASE_COMMIT ('.$commit['setting'].') is not the commit in this app\'s .git ('.$commit['git'].'). The setting is used; update it from your deploy, or unset it to use .git.');
        } elseif ($commit['source'] === 'git' && is_string($setting) && $setting !== '') {
            $this->warn('Warning: RUNRESQ_RELEASE_COMMIT is not a full 40-character lowercase commit id, so the commit in .git ('.$commit['git'].') is used.');
        } elseif ($commit['source'] === null) {
            $this->warn('Warning: no commit is known for this server: set RUNRESQ_RELEASE_COMMIT from your deploy (the app has no readable .git). Without it a fix that starts from what is live cannot find its starting point.');
        }
        if ($commit['commit'] !== null) {
            $this->line('Commit reported to the hub: '.substr($commit['commit'], 0, 12).' (from '.($commit['source'] === 'setting' ? 'RUNRESQ_RELEASE_COMMIT' : 'the app\'s .git').'). If you set RUNRESQ_RELEASE_COMMIT, update it on every deploy: a deploy that leaves it unchanged is never seen by the hub.');
        }
    }

    /** Extra database connections are read in a child process; where none can be started they are not read, and this says so. */
    private function reportExtraDatabases(): void
    {
        $named = ExtraDatabases::names(config('runresq-sensor.metrics.db_connections'), $this->laravel['config']);
        if ($named !== [] && ! ExtraDatabases::available($this->laravel->basePath())) {
            $this->warn('Warning: RUNRESQ_METRICS_DB_CONNECTIONS names '.implode(', ', $named).', but this server cannot read them here (proc_open is disabled, artisan is missing, no PHP program was found, or this is Windows), so those databases are not read.');
        }
    }

    private function warnIfSchedulerIsIdle(StoreHealth $health): void
    {
        if (! config('runresq-sensor.metrics.enabled', true)) {
            return;
        }
        $age = $health->inspect()['marker_age'];
        if ($age === null) {
            $this->warn('Warning: the Laravel scheduler has not run the sensor yet, so no readings will be sent. Add `* * * * * php artisan schedule:run` to the crontab of the user your web server runs as, then run `php artisan runresq-sensor:doctor`.');
        } elseif ($age > self::SCHEDULER_STALE_SECONDS) {
            $this->warn("Warning: the Laravel scheduler last ran the sensor {$age} seconds ago; it should run every minute. Check that `php artisan schedule:run` is in the crontab of the user your web server runs as, then run `php artisan runresq-sensor:doctor`.");
        }
    }

    /** @return array<string, mixed> the smallest event the hub's ingest rules accept, marked as a test (it never becomes a ticket) */
    private function testEvent(): array
    {
        return [
            'is_test' => true,
            'exception_class' => 'RunResq\\Sensor\\VerifyTestEvent',
            'environment_name' => (string) (config('runresq-sensor.environment') ?: $this->laravel->environment()),
            'release_version' => (string) (config('runresq-sensor.release_version') ?: 'unknown'),
            'occurred_at' => Carbon::now('UTC')->format('Y-m-d\TH:i:s.uP'),
            'sensor_event_id' => strtolower((string) Str::uuid()),
            'message' => 'RunRESQ sensor verification test event',
        ];
    }

    /** The plain reason a step failed, or null when it succeeded. */
    private function reason(Result $r, string $step): ?string
    {
        return match (true) {
            $r->status >= 200 && $r->status < 300 => null,
            $r->status === 0 => "The hub could not be reached for the {$step} (check RUNRESQ_ENDPOINT and the network).",
            $r->refusedKey() => "The hub did not accept the API key for the {$step} (check RUNRESQ_API_KEY).",
            $r->status === 422 => "The hub refused the {$step}; update the sensor.",
            $r->status === 404 => 'The hub has no such address: check RUNRESQ_ENDPOINT is your tenant\'s address.',
            $r->status === 426 => "The hub does not support this sensor's contract version (RUNRESQ_CONTRACT); update the sensor.",
            $r->status === 429 => "The hub is rate limiting the {$step}; try again".($r->retryAfter !== null ? " in {$r->retryAfter} seconds." : ' shortly.'),
            default => "The hub answered the {$step} with an unexpected status ({$r->status}).",
        };
    }

    private function failed(string $reason): int
    {
        $this->error($reason);

        return self::FAILURE;
    }
}
