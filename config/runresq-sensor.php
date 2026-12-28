<?php

declare(strict_types=1);

return [
    // The release the host app runs (the ingest contract requires it); 'unknown' when unset.
    'release_version' => env('RUNRESQ_RELEASE'),

    // Optional: the 40-character lowercase git commit the app runs. When valid it is sent with each event and the hub's sandbox checks out that commit; when unset or malformed it is omitted.
    // When unset (or not a full id) the sensor reads the commit from the app's own `.git` with file reads only; the setting wins when both exist.
    'release_commit' => env('RUNRESQ_RELEASE_COMMIT'),

    // Optional secret that lets the hub group the same bug the same way whatever a PII rule redacts. The sensor sends only a keyed digest of the message, never the key.
    // Every node of one system must share the same value; changing it splits that system's open groups once. Unset: no digest is sent and the hub groups by the message it receives.
    'fingerprint_key' => env('RUNRESQ_FINGERPRINT_KEY'),

    // Defaults to the host's APP_ENV.
    'environment' => env('RUNRESQ_ENVIRONMENT'),

    // Optional: the only environments whose error events are sent (comma separated, case-insensitive). Unset or empty: every environment sends, and the hub decides which open tickets
    // (production and the environments an operator switched on). Metrics, facts and the verify command's test event are sent from every environment either way.
    'report_environments' => env('RUNRESQ_REPORT_ENVIRONMENTS'),

    // Browser error capture (off by default). On, the app answers `POST /runresq/error` and the Blade directive `@runresqBrowserErrors` prints the script that reports a page's JavaScript errors to it. Browser errors open
    // their own tickets and never count in the error rate. Needs a hub that knows them.
    'browser_errors' => (bool) env('RUNRESQ_BROWSER_ERRORS', false),

    // The hub's tenant host, e.g. https://acme.runresq.example, and this installation's API key (POST /sensors issues it).
    // Without both, nothing is sent and nothing is buffered.
    'endpoint' => env('RUNRESQ_ENDPOINT'),

    'api_key' => env('RUNRESQ_API_KEY'),

    // The ingest contract major this package speaks (POST /ingest/v{n}/events).
    'contract_major' => (int) env('RUNRESQ_CONTRACT', 4),

    // Where the ring buffer lives; storage/runresq-sensor/buffer when unset.
    'buffer_path' => env('RUNRESQ_BUFFER_PATH'),

    // The widget relay (the reporter widget posts to the client application, never to the hub). `prefix` is the URL path of the three routes
    // (POST report, GET config, GET runresq-widget.js); `throttle` is the relay's own limit as `requests,minutes` per address (default 60,1; empty switches it off, for a host that
    // throttles in its own `middleware`); `middleware` is what the host adds to them (never `web`: the reporter has no session);
    // `report_buffer_max` is how many undelivered reports the host's disk may hold (a full buffer refuses the next report; 1-10000).
    'widget' => [
        'prefix' => env('RUNRESQ_WIDGET_PREFIX', 'runresq'),
        'throttle' => env('RUNRESQ_WIDGET_THROTTLE', '60,1'),
        'middleware' => [],
        'report_buffer_max' => (int) env('RUNRESQ_REPORT_BUFFER_MAX', 1000),
    ],

    // Business heartbeats and counts: what the app says it expects, so the hub can tell you when it does not happen (a nightly import that did not run, an hour with no orders).
    // `heartbeats`: name => minutes (the name must be beaten at least that often). `counts`: name => minutes, or ['per_minutes' => 60, 'at_least' => 1] (the amount counted over the period should reach `at_least`;
    // without it the count is only recorded). Names are letters, digits and . _ : - (at most 40, no all-digit, UUID or long hex part), 50 in all; periods are 1-43200 minutes. In the app: `RunResq::heartbeat('import.nightly')`
    // and `RunResq::count('orders.created')`. A name that is not declared here is ignored with one log line. Needs a hub that knows them (deploy the hub first); an older hub just does not see them.
    'business' => [
        'heartbeats' => [],
        'counts' => [],
    ],

    // The metrics sampler (sensor contract v4). `interval` is seconds between samples (60-300; the scheduler ticks once a minute);
    // `instance` names this server when the app runs on several (letters, digits and . _ : / - only, at most 64); unset, no instance is sent (the hub's monitor keys stay as they were) and the server's host name rides apart, for the hub's server list only.
    'metrics' => [
        'enabled' => (bool) env('RUNRESQ_METRICS_ENABLED', true),
        'interval' => (int) env('RUNRESQ_METRICS_INTERVAL', 60),
        'instance' => env('RUNRESQ_INSTANCE'),
        // Queues to read, by name (`default,emails`; up to 20), and mounts as `name=path` (`app=/var/www,data=/var/data`; up to 20).
        // The subject sent is the name, never the path. Unset: the connection's own queue and the app's volume as `app`.
        'queues' => env('RUNRESQ_METRICS_QUEUES'),
        'mounts' => env('RUNRESQ_METRICS_MOUNTS'),
        // Extra database connections to read, by their name in `config/database.php` (`reports,analytics`; up to 5). Their readings carry the connection's name as the subject; the default connection keeps none.
        // Read after the app's own readings, with a 2 second connection limit, and skipped for 10 minutes after a failure. Unset: only the default connection.
        'db_connections' => env('RUNRESQ_METRICS_DB_CONNECTIONS'),
    ],

    // Request-path telemetry: a terminable middleware appends one line per request to a window file; `enabled` false installs no middleware. Needs the metrics sampler on.
    'requests' => [
        'enabled' => (bool) env('RUNRESQ_REQUESTS_ENABLED', true),
    ],

    // App facts: the app's PHP, framework and release versions, the scheduled jobs' last runs (name, cron, duration, outcome), the outside services it calls (host NAME, calls, errors, p95) and its slow queries
    // (the statement with EVERY literal removed, never a value or a binding). One closed document, POST /ingest/v4/facts, every five minutes at most. OFF by default; docs/facts.md lists exactly what is sent.
    // `slow_query_ms` is the threshold (50-60000). Needs the endpoint, the API key and the Laravel scheduler.
    'facts' => [
        'enabled' => (bool) env('RUNRESQ_FACTS_ENABLED', false),
        'slow_query_ms' => (int) env('RUNRESQ_SLOW_QUERY_MS', 500),
        // Outside hosts with more than 3 labels, or more than 20 subdomains of one parent in a window, are sent as `*.parent`. Hosts listed here (comma separated, up to 50) are never collapsed.
        // The installed Composer packages (name and version only), once a day with the facts document. Within `enabled`.
        'packages' => (bool) env('RUNRESQ_FACTS_PACKAGES', true),
        'hosts_allow' => env('RUNRESQ_FACTS_HOSTS_ALLOW'),
    ],

    // Data checks: the app's own checks of its data ("orders stuck for a day"), each a class that implements `RunResq\Sensor\Contracts\DataCheck` and answers with ONE COUNT. Put the classes in `app/DataChecks` (found by
    // themselves) or list them in `classes`. Run by `runresq-sensor:checks` (hourly, from the Laravel scheduler), each check in its own child process with a read-only database transaction, a 25 second statement limit
    // and a 30 second stop; a check runs once a day unless its name is in `hourly` (comma separated, up to 20). Only the count, the outcome and the time are sent: never a row, an id or a text. Needs the metrics sampler on.
    'checks' => [
        'enabled' => (bool) env('RUNRESQ_CHECKS_ENABLED', true),
        'classes' => [],
        'hourly' => env('RUNRESQ_CHECKS_HOURLY'),
    ],

    // Master switch: false installs no hook at all, and the widget relay answers 404.
    'enabled' => (bool) env('RUNRESQ_SENSOR_ENABLED', true),
];
