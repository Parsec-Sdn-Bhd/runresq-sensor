<?php

declare(strict_types=1);

namespace RunResq\Sensor;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;
use RunResq\Sensor\Browser\BrowserCapture;
use RunResq\Sensor\Buffer\ClosingReport;
use RunResq\Sensor\Buffer\CountsReport;
use RunResq\Sensor\Buffer\Flusher;
use RunResq\Sensor\Buffer\ReportBuffer;
use RunResq\Sensor\Buffer\ReportDrain;
use RunResq\Sensor\Buffer\RingBuffer;
use RunResq\Sensor\Business\BusinessDeclaration;
use RunResq\Sensor\Business\BusinessReporter;
use RunResq\Sensor\Business\BusinessStore;
use RunResq\Sensor\Capture\Breadcrumbs\BreadcrumbRing;
use RunResq\Sensor\Capture\CaptureException;
use RunResq\Sensor\Capture\Pipeline;
use RunResq\Sensor\Capture\RecordsRequests;
use RunResq\Sensor\Checks\DataChecks;
use RunResq\Sensor\Console\CheckRunCommand;
use RunResq\Sensor\Console\ChecksCommand;
use RunResq\Sensor\Console\DbReadCommand;
use RunResq\Sensor\Console\DoctorCommand;
use RunResq\Sensor\Console\FactsCommand;
use RunResq\Sensor\Console\FlushCommand;
use RunResq\Sensor\Console\SampleCommand;
use RunResq\Sensor\Console\VerifyCommand;
use RunResq\Sensor\Contracts\AttachmentRelayTransport;
use RunResq\Sensor\Contracts\Counter;
use RunResq\Sensor\Contracts\FactsTransport;
use RunResq\Sensor\Contracts\MetricsTransport;
use RunResq\Sensor\Contracts\RelayTransport;
use RunResq\Sensor\Contracts\ReportTransport;
use RunResq\Sensor\Contracts\Sink;
use RunResq\Sensor\Contracts\Transport;
use RunResq\Sensor\Counters\FileCounter;
use RunResq\Sensor\Facts\FactsAggregator;
use RunResq\Sensor\Facts\FactsCapture;
use RunResq\Sensor\Facts\FactsDrain;
use RunResq\Sensor\Facts\FactsRecorder;
use RunResq\Sensor\Facts\FactsSupport;
use RunResq\Sensor\Facts\IndexHints;
use RunResq\Sensor\Facts\InstalledPackages;
use RunResq\Sensor\Facts\LargestTables;
use RunResq\Sensor\Facts\OutsideHost;
use RunResq\Sensor\Health\StoreHealth;
use RunResq\Sensor\Health\StoreWatch;
use RunResq\Sensor\Metrics\Collectors\CacheCollector;
use RunResq\Sensor\Metrics\Collectors\DatabaseCollector;
use RunResq\Sensor\Metrics\Collectors\DiskCollector;
use RunResq\Sensor\Metrics\Collectors\ErrorRateCollector;
use RunResq\Sensor\Metrics\Collectors\LoadCollector;
use RunResq\Sensor\Metrics\Collectors\MemoryCollector;
use RunResq\Sensor\Metrics\Collectors\QueueCollector;
use RunResq\Sensor\Metrics\Collectors\ReplicaCollector;
use RunResq\Sensor\Metrics\Collectors\SchedulerCollector;
use RunResq\Sensor\Metrics\Collectors\WorkerCollector;
use RunResq\Sensor\Metrics\ExtraDatabases;
use RunResq\Sensor\Metrics\MetricBatchSchema;
use RunResq\Sensor\Metrics\MetricBuffer;
use RunResq\Sensor\Metrics\MetricDrain;
use RunResq\Sensor\Metrics\MetricTargets;
use RunResq\Sensor\Metrics\ProcessReader;
use RunResq\Sensor\Metrics\RequestAggregator;
use RunResq\Sensor\Metrics\RequestRecorder;
use RunResq\Sensor\Metrics\RequestsSupport;
use RunResq\Sensor\Metrics\Sampler;
use RunResq\Sensor\Metrics\Scope;
use RunResq\Sensor\Scrub\PiiRulesStore;
use RunResq\Sensor\Scrub\Scrubber;
use RunResq\Sensor\Sinks\HttpSink;
use RunResq\Sensor\Sinks\NullSink;
use RunResq\Sensor\Transport\ContractMajors;
use RunResq\Sensor\Transport\HttpTransport;
use RunResq\Sensor\Widget\ConfigCache;
use RunResq\Sensor\Wire\EventEncoder;
use Throwable;

/**
 * Hooks the host's exception handler. The hook is a `reportable` callback that does not stop the
 * host's own reporters, and everything it does is inside a try/catch: the sensor never raises into the host's error
 * path (AC4). The Pipeline is resolved at report time, so a rebound Scrubber, Sink or Counter is the one used.
 */
final class SensorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/runresq-sensor.php', 'runresq-sensor');

        // The client's own PII rules: read from a file the flush refreshes; the capture path never asks the hub.
        $this->app->singleton(PiiRulesStore::class, fn ($app): PiiRulesStore => new PiiRulesStore($app->storagePath('runresq-sensor/pii-rules.json'), fn (): float => microtime(true)));
        $this->app->bind(Scrubber::class, fn ($app): Scrubber => new Scrubber(rules: $app->make(PiiRulesStore::class)->rules()));
        // Keyed (an endpoint and an API key configured): the write-ahead buffer and the transport. Not yet keyed: nothing is sent.
        $this->app->singleton(RingBuffer::class, fn ($app): RingBuffer => new RingBuffer($app['config']->get('runresq-sensor.buffer_path') ?: $app->storagePath('runresq-sensor/buffer')));
        $this->app->singleton(ContractMajors::class, fn ($app): ContractMajors => new ContractMajors($app->storagePath('runresq-sensor/contract-major.json'), (int) $app['config']->get('runresq-sensor.contract_major')));
        $this->app->singleton(Transport::class, fn ($app): Transport => new HttpTransport(
            (string) $app['config']->get('runresq-sensor.endpoint'),
            (string) $app['config']->get('runresq-sensor.api_key'),
            (int) $app['config']->get('runresq-sensor.contract_major'),
            $app->make(ContractMajors::class),
        ));
        // The widget relay: the same transport and key, a second buffer for the reports (a full one refuses, it never evicts).
        $this->app->singleton(RelayTransport::class, function ($app): RelayTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof RelayTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('runresq-sensor.endpoint'),
                (string) $app['config']->get('runresq-sensor.api_key'),
                (int) $app['config']->get('runresq-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(AttachmentRelayTransport::class, function ($app): AttachmentRelayTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof AttachmentRelayTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('runresq-sensor.endpoint'),
                (string) $app['config']->get('runresq-sensor.api_key'),
                (int) $app['config']->get('runresq-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(ReportBuffer::class, function ($app): ReportBuffer {
            $max = $app['config']->get('runresq-sensor.widget.report_buffer_max');

            return new ReportBuffer(
                ($app['config']->get('runresq-sensor.buffer_path') ?: $app->storagePath('runresq-sensor/buffer')).'/reports',
                max: is_int($max) && $max >= 1 && $max <= 10_000 ? $max : ReportBuffer::MAX_REPORTS,
            );
        });
        $this->app->singleton(ConfigCache::class, fn ($app): ConfigCache => new ConfigCache($app->storagePath('runresq-sensor/widget-config.json'), fn (): float => microtime(true)));
        // Part 12: the browser errors' own small buffer and its own flusher (own lock, own backoff), drained by the main flush AFTER the server errors.
        $this->app->singleton('runresq-sensor.browser-buffer', fn ($app): RingBuffer => new RingBuffer(($app['config']->get('runresq-sensor.buffer_path') ?: $app->storagePath('runresq-sensor/buffer')).'/browser', maxEvents: BrowserCapture::MAX_EVENTS));
        $this->app->singleton('runresq-sensor.browser-flusher', fn ($app): Flusher => new Flusher(
            $app->make('runresq-sensor.browser-buffer'),
            $app->make(Transport::class),
            $app->make(Counter::class),
            ($app['config']->get('runresq-sensor.buffer_path') ?: $app->storagePath('runresq-sensor/buffer')).'/browser-flush.lock',
            piiRules: $app->make(PiiRulesStore::class),
            // It cleans with the rules held; only the events' flusher asks the hub for them.
            fetchesRules: false,
        ));
        $this->app->bind(BrowserCapture::class, fn ($app): BrowserCapture => new BrowserCapture(
            $app->make('runresq-sensor.browser-buffer'),
            $app->make(Scrubber::class),
            new EventEncoder(self::releaseCommit($app)),
            $app->make(Counter::class),
            (string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()),
            $app['config']->get('runresq-sensor.release_version'),
            Sensor::reportsFrom((string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()), $app['config']->get('runresq-sensor.report_environments')),
            function (string $path) use ($app): ?string {
                try {
                    $route = $app['router']->getRoutes()->match(Request::create($path, 'GET'));

                    return $route->isFallback || str_contains($route->uri(), '{fallbackPlaceholder}') ? null : $route->uri();
                } catch (Throwable) {
                    return null;
                }
            },
            function () use ($app): void {
                if (($app->make('runresq-sensor.detaches'))()) {
                    $app->make(Flusher::class)->scheduleAfterResponse(fn (\Closure $callback) => $app->terminating($callback));
                }
            },
        ));
        // The closing buffer report needs a transport that can send it; a bound Transport that cannot sends events only.
        $this->app->singleton(Flusher::class, function ($app): Flusher {
            $buffer = $app->make(RingBuffer::class);
            $transport = $app->make(Transport::class);

            return new Flusher(
                $buffer,
                $transport,
                $app->make(Counter::class),
                ($app['config']->get('runresq-sensor.buffer_path') ?: $app->storagePath('runresq-sensor/buffer')).'/flush.lock',
                closing: $transport instanceof ReportTransport ? new ClosingReport($buffer, $transport, $app->make(Counter::class)) : null,
                reports: $transport instanceof RelayTransport ? new ReportDrain($app->make(ReportBuffer::class), $transport, $app->make(Counter::class)) : null,
                piiRules: $app->make(PiiRulesStore::class),
                counts: $transport instanceof ReportTransport ? new CountsReport($app->storagePath('runresq-sensor/counts-report.json'), $transport, $app->make(Counter::class)) : null,
                browser: $app['config']->get('runresq-sensor.browser_errors') ? $app->make('runresq-sensor.browser-flusher') : null,
            );
        });
        // The metrics sampler (sensor contract v4): its own bounded queue beside the ring buffer, never inside it.
        $this->app->singleton(MetricBuffer::class, fn ($app): MetricBuffer => new MetricBuffer($app->storagePath('runresq-sensor/metrics')));
        $this->app->singleton(Sampler::class, function ($app): Sampler {
            // What the install names: queues by name, mounts as name=path (the NAME is the subject). A bad entry is dropped and counted.
            [$queues, $badQueues] = MetricTargets::queues($app['config']->get('runresq-sensor.metrics.queues'));
            [$mounts, $badMounts] = MetricTargets::mounts($app['config']->get('runresq-sensor.metrics.mounts'), $app->basePath());
            for ($i = $badQueues + $badMounts; $i > 0; $i--) {
                $app->make(Counter::class)->increment(Sampler::FAILURES);
            }
            $dbHost = $app['config']->get('database.connections.'.$app['config']->get('database.default').'.host');

            return new Sampler(
                [
                    new QueueCollector($app, $queues), new WorkerCollector, new SchedulerCollector, new CacheCollector,
                    new ErrorRateCollector($app->make(Counter::class), $app->storagePath('runresq-sensor/error-rate-'.Scope::serverKey(self::instance($app) ?? (string) (($app->make('runresq-sensor.hostname'))()), $app->make('runresq-sensor.git-base')).'.json'), fn (): float => microtime(true)),
                    new LoadCollector, new MemoryCollector, new DiskCollector($mounts),
                    // The gated readings are not even read while the hub refuses them (MetricDrain's memory).
                    new DatabaseCollector(fn (): bool => $app->make('runresq-sensor.db-stats-support')->allowed(), $app->storagePath('runresq-sensor/db-size.json'), extraGated: fn (): bool => $app->make('runresq-sensor.db-extra-stats-support')->allowed(), statsState: $app->storagePath('runresq-sensor/db-stats-state.json')),
                    new ReplicaCollector(fn (): bool => $app->make('runresq-sensor.db-extra-stats-support')->allowed(), $app['config'], $app->storagePath('runresq-sensor/db-stats-state.json')),
                ],
                $app->make(MetricBuffer::class),
                $app->make(RingBuffer::class),
                $app->make(Counter::class),
                self::instance($app),
                fn (): string => Scope::host(),
                fn (): string => Scope::database(is_string($dbHost) ? $dbHost : null),
                identity: self::identity($app),
                business: $app->make(BusinessReporter::class),
                extras: ExtraDatabases::available($app->basePath())
                    ? new ExtraDatabases(
                        ExtraDatabases::names($app['config']->get('runresq-sensor.metrics.db_connections'), $app['config']),
                        $app->storagePath('runresq-sensor/db-extras.json'),
                        fn (string $name): ?array => (new ProcessReader(ExtraDatabases::command($app->basePath())))->read($name),
                    )
                    : null,
                checks: fn (): ?array => ! $app->make('runresq-sensor.checks-support')->allowed() ? null : ((bool) $app['config']->get('runresq-sensor.checks.enabled', true) ? $app->make(DataChecks::class)->block() : $app->make(DataChecks::class)->withdraw()),
                checksSent: fn (array $block) => $app->make(DataChecks::class)->markSent($block),
            );
        });
        // the request path appends to window files here; the sampler's command folds the closed ones into `requests` batches.
        $this->app->singleton(RequestRecorder::class, fn ($app): RequestRecorder => new RequestRecorder($app->storagePath('runresq-sensor/requests'), $app->make(Counter::class)));
        $this->app->singleton(RequestsSupport::class, fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/requests-support.json')));
        $this->app->singleton('runresq-sensor.identity-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/identity-support.json')));
        $this->app->singleton('runresq-sensor.business-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/business-support.json')));
        // Business heartbeats and counts (features plan part 1): declared in config, recorded in files of this server's own, reported with the sampler's batch.
        $this->app->singleton(BusinessReporter::class, function ($app): BusinessReporter {
            $declared = BusinessDeclaration::fromConfig($app['config']->get('runresq-sensor.business'));
            for ($i = $declared->rejected; $i > 0; $i--) {
                $app->make(Counter::class)->increment(Sampler::FAILURES);
            }

            return new BusinessReporter($declared, new BusinessStore($app->storagePath('runresq-sensor/business')), null, function (string $line) use ($app): void {
                $app->make('log')->warning($line);
            });
        });
        $this->app->singleton('runresq-sensor.checks-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/checks-support.json')));
        $this->app->singleton(DataChecks::class, function ($app): DataChecks {
            $c = $app['config'];
            $hourly = $c->get('runresq-sensor.checks.hourly');
            $names = is_array($hourly) ? $hourly : array_filter(array_map('trim', explode(',', (string) $hourly)));

            return new DataChecks($app, $app->storagePath('runresq-sensor/checks-state.json'), array_values((array) $c->get('runresq-sensor.checks.classes', [])), array_slice(array_values($names), 0, MetricBatchSchema::MAX_CHECKS));
        });
        $this->app->singleton('runresq-sensor.runtime-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/runtime-support.json')));
        $this->app->singleton('runresq-sensor.facts-environment-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/facts-environment-support.json')));
        $this->app->singleton('runresq-sensor.db-stats-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/db-stats-support.json')));
        $this->app->singleton('runresq-sensor.db-extra-stats-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/db-extra-stats-support.json')));
        $this->app->singleton(RequestAggregator::class, function ($app): RequestAggregator {
            $host = parse_url((string) $app['config']->get('app.url'), PHP_URL_HOST);

            return new RequestAggregator(
                $app->make(RequestRecorder::class), $app->make(MetricBuffer::class), $app->make(RingBuffer::class), $app->make(Counter::class), $app->make(RequestsSupport::class),
                self::instance($app),
                is_string($host) ? strtolower($host) : null,
                identity: self::identity($app),
            );
        });
        $this->app->singleton(MetricDrain::class, fn ($app): MetricDrain => new MetricDrain(
            $app->make(MetricBuffer::class),
            $app->make(MetricsTransport::class),
            $app->make(RingBuffer::class),
            $app->make(Counter::class),
            requests: $app->make(RequestsSupport::class),
            gated: ['db_stats' => $app->make('runresq-sensor.db-stats-support'), 'db_extra_stats' => $app->make('runresq-sensor.db-extra-stats-support')],
            identity: $app->make('runresq-sensor.identity-support'),
            runtime: $app->make('runresq-sensor.runtime-support'),
            business: $app->make('runresq-sensor.business-support'),
            checks: $app->make('runresq-sensor.checks-support'),
        ));
        $this->app->singleton(MetricsTransport::class, function ($app): MetricsTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof MetricsTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('runresq-sensor.endpoint'),
                (string) $app['config']->get('runresq-sensor.api_key'),
                (int) $app['config']->get('runresq-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        // whether THIS user can use the disk store (php-fpm and the scheduler must share it).
        $this->app->singleton(StoreHealth::class, fn ($app): StoreHealth => new StoreHealth($app->storagePath('runresq-sensor')));
        $this->app->singleton(StoreWatch::class, fn ($app): StoreWatch => new StoreWatch($app->make(StoreHealth::class), $app->make(Counter::class), $app->storagePath('runresq-sensor')));
        // App facts: its own window files, support memory and pending document, beside and never inside the metric queue.
        $this->app->singleton(FactsRecorder::class, fn ($app): FactsRecorder => new FactsRecorder($app->storagePath('runresq-sensor/facts'), $app->make(Counter::class)));
        $this->app->singleton(FactsSupport::class, fn ($app): FactsSupport => new FactsSupport($app->storagePath('runresq-sensor/facts-support.json')));
        $this->app->singleton(FactsAggregator::class, function ($app): FactsAggregator {
            $release = $app['config']->get('runresq-sensor.release_version');

            return new FactsAggregator($app->make(FactsRecorder::class), function () use ($app, $release): array {
                $versions = ['php' => PHP_VERSION, 'framework' => $app->version()];
                if (is_string($release) && preg_match('/^[A-Za-z0-9._+~-]{1,64}$/D', $release) === 1) {
                    $versions['app'] = $release;
                }

                return $versions;
            }, self::instance($app), null, self::hostsAllow($app['config']->get('runresq-sensor.facts.hosts_allow')), (bool) $app['config']->get('runresq-sensor.facts.packages', true) ? InstalledPackages::list(...) : null, fn (): array => $app->make(StoreHealth::class)->problems(),
                // Only while the hub has not refused the key (an older hub's closed schema refuses it; FactsDrain remembers that for an hour).
                fn (): ?array => $app->make('runresq-sensor.db-tables-support')->allowed() ? LargestTables::list() : null,
                fn (): ?string => $app->make('runresq-sensor.db-tables-support')->allowed() ? LargestTables::driver() : null,
                self::environment($app),
                (bool) $app['config']->get('runresq-sensor.facts.packages', true) ? InstalledPackages::totalNow(...) : null,
                fn (): ?array => $app->make('runresq-sensor.index-hints-support')->allowed() ? IndexHints::list(state: $app->storagePath('runresq-sensor/index-hints-state.json')) : null);
        });
        $this->app->singleton('runresq-sensor.index-hints-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/index-hints-support.json')));
        $this->app->singleton('runresq-sensor.db-tables-support', fn ($app): RequestsSupport => new RequestsSupport($app->storagePath('runresq-sensor/db-tables-support.json')));
        $this->app->singleton(FactsTransport::class, function ($app): FactsTransport {
            $transport = $app->make(Transport::class);

            return $transport instanceof FactsTransport ? $transport : new HttpTransport(
                (string) $app['config']->get('runresq-sensor.endpoint'),
                (string) $app['config']->get('runresq-sensor.api_key'),
                (int) $app['config']->get('runresq-sensor.contract_major'),
                $app->make(ContractMajors::class),
            );
        });
        $this->app->singleton(FactsDrain::class, fn ($app): FactsDrain => new FactsDrain(
            $app->make(FactsAggregator::class), $app->make(FactsTransport::class), $app->make(FactsSupport::class), $app->make(RingBuffer::class), $app->make(Counter::class),
            $app->storagePath('runresq-sensor/facts-pending.json'),
            tables: $app->make('runresq-sensor.db-tables-support'),
            environment: $app->make('runresq-sensor.facts-environment-support'),
            hints: $app->make('runresq-sensor.index-hints-support'),
        ));
        // Where the commit read from `.git` is kept between runs: one file per release folder per server ({@see Release\CommitReader::memoryPath()}).
        $this->app->bind('runresq-sensor.commit-memory', function ($app): string {
            $host = ($app->make('runresq-sensor.hostname'))();

            return Release\CommitReader::memoryPath($app->storagePath('runresq-sensor'), self::instance($app) ?? (is_string($host) ? $host : ''), $app->make('runresq-sensor.git-base'));
        });
        // Overridable (a test): the folder whose `.git` names the commit this server runs (the app's base path).
        $this->app->bind('runresq-sensor.git-base', fn ($app): string => $app->basePath());
        // Overridable (a test): the server's host name, this server's `instance` when RUNRESQ_INSTANCE is unset.
        $this->app->bind('runresq-sensor.hostname', fn (): \Closure => fn (): string|false => gethostname());
        // Overridable (a test, a host that knows better): whether the SAPI detaches the client before `terminating` runs.
        $this->app->bind('runresq-sensor.detaches', fn (): \Closure => HttpSink::detachesClient(...));
        $this->app->bind(Sink::class, fn ($app): Sink => $app['config']->get('runresq-sensor.endpoint') && $app['config']->get('runresq-sensor.api_key')
            ? new HttpSink($app->make(RingBuffer::class), $app->make(Flusher::class), $app->make(Counter::class), fn (\Closure $callback) => $app->terminating($callback), $app->make('runresq-sensor.detaches'))
            : new NullSink);
        $this->app->singleton(Counter::class, fn ($app): Counter => new FileCounter($app->storagePath('runresq-sensor/counters.json')));
        $this->app->bind(Pipeline::class, fn ($app): Pipeline => new Pipeline(
            new CaptureException,
            $app->make(Scrubber::class),
            new EventEncoder(self::releaseCommit($app)),
            $app->make(Sink::class),
            $app->make(Counter::class),
            (string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()),
            $app['config']->get('runresq-sensor.release_version'),
            $app->basePath(),
            $app->make(BreadcrumbRing::class),
            self::stringOrNull($app['config']->get('runresq-sensor.metrics.instance')),
            self::stringOrNull($app['config']->get('runresq-sensor.fingerprint_key')),
            Sensor::reportsFrom((string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()), $app['config']->get('runresq-sensor.report_environments')),
        ));
        $this->app->singleton(BreadcrumbRing::class, fn (): BreadcrumbRing => new BreadcrumbRing);
    }

    /** @return list<string> the install's vouched-for outside hosts: valid names only, at most 50 */
    private static function hostsAllow(mixed $value): array
    {
        $names = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');
        $out = [];
        foreach ($names as $name) {
            $name = strtolower(trim((string) $name));
            if (OutsideHost::valid($name) && ! str_starts_with($name, '*.')) {
                $out[] = $name;
            }
        }

        return array_slice(array_values(array_unique($out)), 0, 50);
    }

    /** This server's `instance`: RUNRESQ_INSTANCE when it is set and an identifier, else none. The host name never becomes it, so the hub's monitor keys stay as they were. */
    private static function instance(Application $app): ?string
    {
        $configured = $app['config']->get('runresq-sensor.metrics.instance');

        return is_string($configured) && $configured !== '' && preg_match(MetricBatchSchema::IDENTIFIER, $configured) === 1 ? $configured : null;
    }

    /** The environment name the error events and the metrics batches carry (RUNRESQ_ENVIRONMENT, else APP_ENV), or null when the schema would refuse it. */
    private static function environment(Application $app): ?string
    {
        $environment = trim((string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()));

        return MetricBatchSchema::environment($environment) ? $environment : null;
    }

    /**
     * The metrics batch's step 2 keys: `release` (RUNRESQ_RELEASE, RUNRESQ_RELEASE_COMMIT), `environment` (the name the error events carry: RUNRESQ_ENVIRONMENT, else APP_ENV) and, without RUNRESQ_INSTANCE, `hostname` (the
     * hub's server row only). A value the schema would refuse is left out.
     *
     * @return array<string, mixed>
     */
    private static function identity(Application $app): array
    {
        $environment = trim((string) ($app['config']->get('runresq-sensor.environment') ?? $app->environment()));
        $host = self::instance($app) === null ? ($app->make('runresq-sensor.hostname'))() : null;

        return array_filter([
            'release' => Metrics\MetricBatch::release($app['config']->get('runresq-sensor.release_version'), self::releaseCommit($app)),
            'environment' => MetricBatchSchema::environment($environment) ? $environment : null,
            'runtime' => ['php' => PHP_VERSION, 'db_driver' => LargestTables::driver()],
            'hostname' => is_string($host) && preg_match(MetricBatchSchema::IDENTIFIER, $host) === 1 ? $host : null,
        ], fn (mixed $v): bool => $v !== null);
    }

    /** The commit this server runs, for events and metrics alike: the setting when it is a full id, else what the last read of `.git` kept (never a read while an error is being handled). */
    private static function releaseCommit(Application $app): ?string
    {
        return Release\CommitReader::known($app['config']->get('runresq-sensor.release_commit'), $app->make('runresq-sensor.commit-memory'));
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public function boot(): void
    {
        $this->bootScheduledFlush();
        $this->seedCommit();
        $this->loadRoutesFrom(__DIR__.'/../routes/widget.php');
        $this->bootBrowserErrors();
        try {
            if (! $this->app['config']->get('runresq-sensor.enabled', true)) {
                return;
            }
            $handler = $this->app->make(ExceptionHandler::class);
            if (! $handler instanceof Handler) {
                return;
            }
            $handler->reportable(function (Throwable $e): void {
                try {
                    $request = $this->app->bound('request') ? $this->app->make('request') : null;
                    $this->app->make(Pipeline::class)->handle($e, $this->app->runningInConsole() && ! $this->app->runningUnitTests() ? null : $request);
                } catch (Throwable) {
                    // Never into the host's error path.
                }
            });
        } catch (Throwable) {
            // A host whose handler cannot be hooked runs without the sensor, not without itself.
        }
    }

    /** The scheduler's per-minute retry; the host must run `schedule:run` for buffered events to leave without a new error. */
    /** The first start of a sensor that has no commit setting reads `.git` once and keeps it; the scheduled flush keeps it fresh after that. */
    /** Part 12: with `RUNRESQ_BROWSER_ERRORS` on, the report route, its two limits (per address, and for the whole app) and the Blade directive exist; with it off, none does. */
    private function bootBrowserErrors(): void
    {
        $this->callAfterResolving('blade.compiler', function ($blade): void {
            $blade->directive('runresqBrowserErrors', fn (string $nonce): string => "<?php echo \\RunResq\\Sensor\\Browser\\Snippet::render({$nonce}); ?>");
        });
        if (! $this->app['config']->get('runresq-sensor.enabled', true) || ! $this->app['config']->get('runresq-sensor.browser_errors', false)) {
            return;
        }
        $this->loadRoutesFrom(__DIR__.'/../routes/browser.php');
    }

    private function seedCommit(): void
    {
        try {
            $config = $this->app['config'];
            if ($config->get('runresq-sensor.enabled', true) && ! is_file($this->app->make('runresq-sensor.commit-memory'))) {
                Release\CommitReader::remember($config->get('runresq-sensor.release_commit'), $this->app->make('runresq-sensor.git-base'), $this->app->make('runresq-sensor.commit-memory'));
            }
        } catch (Throwable) {
            // Never into the host.
        }
    }

    private function bootScheduledFlush(): void
    {
        try {
            if ($this->app->runningInConsole()) {
                $this->commands([FlushCommand::class, SampleCommand::class, FactsCommand::class, DoctorCommand::class, VerifyCommand::class, DbReadCommand::class, ChecksCommand::class, CheckRunCommand::class]);
            }
            $this->bootMetrics();
            $this->bootBreadcrumbs();
            $this->bootFacts();
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $this->perServerLock($schedule->command('runresq-sensor:flush')->everyMinute());
                if ($this->metricsOn()) {
                    $this->perServerLock($schedule->command('runresq-sensor:sample')->everyMinute());
                }
                if ($this->factsOn()) {
                    $this->perServerLock($schedule->command('runresq-sensor:facts')->everyMinute());
                }
                if ($this->metricsOn() && $this->app['config']->get('runresq-sensor.checks.enabled', true)) {
                    // Hourly, at a minute of this server's own, so the servers of one app do not all start at the top of the hour.
                    $this->perServerLock($schedule->command('runresq-sensor:checks')->hourlyAt(crc32((string) gethostname()) % 60)->runInBackground());
                }
            });
        } catch (Throwable) {
            // A host whose scheduler cannot take the command runs without the retry, not without itself.
        }
    }

    /**
     * `withoutOverlapping(5)` with a lock name of this server's own. The scheduler's default name is the same on every server, and the lock lives in the app's cache: with a cache the servers share, one server's run
     * blocked the others (cron starts them in the same second), and a server killed mid-run held the rest off for up to five minutes. `createMutexNameUsing` is on the scheduler's event in every Laravel the sensor supports (11 to 13).
     */
    private function perServerLock(Event $event): void
    {
        $event->withoutOverlapping(5);
        $app = $this->app;
        $event->createMutexNameUsing(function (Event $e) use ($app): string {
            $server = self::instance($app);
            if ($server === null) {
                $host = ($app->make('runresq-sensor.hostname'))();
                $server = is_string($host) && $host !== '' ? $host : 'server';
            }

            return 'framework'.DIRECTORY_SEPARATOR.'schedule-'.sha1($e->expression.$e->command).'-'.sha1($server);
        });
    }

    /**
     * a request or job begins with the ring on only when the operator's flag file says so (one `is_file`); the query listener returns at once on an inactive ring. Never into the host's own path.
     */
    private function bootBreadcrumbs(): void
    {
        if (! (bool) $this->app['config']->get('runresq-sensor.enabled', true)) {
            return;
        }
        $begin = function (): void {
            try {
                $this->app->make(BreadcrumbRing::class)->begin($this->app->make(PiiRulesStore::class)->breadcrumbsEnabled());
            } catch (Throwable) {
                // Off, never an error.
            }
        };
        // The ring is also emptied and switched off when the unit of work ends (and between queue loops): an exception raised BEFORE routing in a long-lived worker must not find the previous request's shapes.
        $end = function (): void {
            try {
                $this->app->make(BreadcrumbRing::class)->begin(false);
            } catch (Throwable) {
                // Never into the host.
            }
        };
        $events = $this->app['events'];
        $events->listen(RouteMatched::class, $begin);
        $events->listen(JobProcessing::class, $begin);
        foreach ([RequestHandled::class, 'Laravel\Octane\Events\RequestTerminated', JobProcessed::class, Looping::class] as $over) {
            $events->listen($over, $end);
        }
        $events->listen(QueryExecuted::class, function (QueryExecuted $query): void {
            try {
                $ring = $this->app->make(BreadcrumbRing::class);
                if ($ring->active()) {
                    $ring->add($query->sql, $query->connection->getDriverName());
                }
            } catch (Throwable) {
                // Never into a query.
            }
        });
    }

    private function factsOn(): bool
    {
        $c = $this->app['config'];

        return (bool) $c->get('runresq-sensor.enabled', true) && (bool) $c->get('runresq-sensor.facts.enabled', false)
            && $c->get('runresq-sensor.endpoint') && $c->get('runresq-sensor.api_key');
    }

    /** App facts: the listeners exist ONLY when the install turned them on and keyed the sensor; off, nothing is registered and nothing runs. */
    private function bootFacts(): void
    {
        if (! $this->factsOn()) {
            return;
        }
        $slow = (int) $this->app['config']->get('runresq-sensor.facts.slow_query_ms', 500);
        $hub = parse_url((string) $this->app['config']->get('runresq-sensor.endpoint'), PHP_URL_HOST);
        $capture = new FactsCapture($this->app->make(FactsRecorder::class), max(50, min(60_000, $slow)), is_string($hub) ? rtrim(strtolower($hub), '.') : null, self::hostsAllow($this->app['config']->get('runresq-sensor.facts.hosts_allow')));
        $events = $this->app['events'];
        $events->listen(QueryExecuted::class, $capture->query(...));
        $events->listen(ScheduledTaskStarting::class, $capture->starting(...));
        $events->listen(ScheduledTaskFinished::class, $capture->finished(...));
        $events->listen(ScheduledTaskFailed::class, $capture->failed(...));
        $events->listen(ScheduledTaskSkipped::class, $capture->skipped(...));
        $events->listen(ResponseReceived::class, $capture->response(...));
        $events->listen(ConnectionFailed::class, $capture->connectionFailed(...));
    }

    private function metricsOn(): bool
    {
        $c = $this->app['config'];

        return (bool) $c->get('runresq-sensor.enabled', true) && (bool) $c->get('runresq-sensor.metrics.enabled', true)
            && $c->get('runresq-sensor.endpoint') && $c->get('runresq-sensor.api_key');
    }

    /** The worker heartbeat: a queue worker's loop writes one cache key, at most every 15 seconds, and a failure to write is the worker's own business, not an error. */
    private function bootMetrics(): void
    {
        if (! $this->metricsOn()) {
            return;
        }
        if ((bool) $this->app['config']->get('runresq-sensor.requests.enabled', true) && (! $this->app->runningInConsole() || $this->app->runningUnitTests())) {
            // a global TERMINABLE middleware; its work is after the response and never throws.
            $kernel = $this->app->make(Kernel::class);
            if ($kernel instanceof HttpKernel) {
                $kernel->pushMiddleware(RecordsRequests::class);
            }
        }
        $last = 0.0;
        $this->app['events']->listen(Looping::class, function () use (&$last): void {
            try {
                $now = microtime(true);
                if ($now - $last >= 15) {
                    $last = $now;
                    Cache::put(WorkerCollector::KEY, (int) $now, 600);
                }
            } catch (Throwable) {
                // Never into the worker loop.
            }
        });
    }
}
