# runresq/sensor

Read-only mirror of the RunRESQ sensor; issues welcome.

RunRESQ's client-side sensor: it captures an exception in a Laravel application, scrubs personal data on the client,
buffers the event locally and sends it to the hub's ingest contract (`POST /ingest/v{n}/events`).

## Install

```bash
composer require runresq/sensor
```

Supported: PHP 8.2 or later and Laravel 11, 12 or 13 (the package is auto-discovered: no provider to register). Then set these in the application's `.env` (the endpoint and the key come from your RunRESQ operator; the key is shown once when it is issued):

```dotenv
RUNRESQ_ENDPOINT=https://your-agency.runresq.example
RUNRESQ_API_KEY=...
RUNRESQ_RELEASE=v1.4.2
RUNRESQ_ENVIRONMENT=production
RUNRESQ_FACTS_ENABLED=true   # optional, off unless set: see "App facts" below; leave it out to send none of it
RUNRESQ_RELEASE_COMMIT=...   # optional; if you set it, update it on EVERY deploy: a deploy that leaves it unchanged is never seen
```

then run `php artisan runresq-sensor:verify` once: it sends the handshake and one test event, which the hub's onboarding Verify step waits for (that event is marked as a test: it is stored but never becomes a ticket). It prints only status lines and exits non-zero, with a plain reason, if the hub cannot be reached or refuses the key. It also warns (exit code unchanged) when the Laravel scheduler has not run the sensor in the last 2 minutes: add `* * * * * php artisan schedule:run` to the crontab of the user your web server runs as, and run `php artisan runresq-sensor:doctor`. The handshake also carries your app's public address (`APP_URL`, as `https://host` only; never a local or private one) so the console can suggest it as an uptime check; it is a suggestion the operator confirms, never probed automatically.

Also make sure the application's scheduler runs (`php artisan schedule:run` every minute, see below). The next uncaught exception is captured, scrubbed on your server and sent to RunRESQ. Every other key is optional and listed in the table that follows.

Every setting (the installation's key is issued by the operator, `POST /sensors`):

| Variable | Meaning |
|---|---|
| `RUNRESQ_ENDPOINT` | The hub's tenant host, e.g. `https://acme.runresq.example` |
| `RUNRESQ_API_KEY` | This installation's API key (shown once when issued) |
| `RUNRESQ_CONTRACT` | The ingest contract major (default 4) |
| `RUNRESQ_RELEASE`, `RUNRESQ_ENVIRONMENT` | The release the app runs and its environment name |
| `RUNRESQ_REPORT_ENVIRONMENTS` | Optional: the only environments whose errors are sent, comma separated, e.g. `production`. Unset or empty: errors are sent from every environment, and the hub opens tickets only for production and the environments your support team switched on. Set it to cut traffic from an environment (by `RUNRESQ_ENVIRONMENT`, else `APP_ENV`) that is not listed. Readings, app facts and the verify test event are sent from every environment either way |
| `RUNRESQ_RELEASE_COMMIT` | Optional: the exact 40-character lowercase git commit the app runs; when it is not set, the sensor reads it from the app's own `.git` folder (files only: it never runs `git` and never looks above the app); when both exist the setting wins and `runresq-sensor:verify` warns if they differ; sent with each event so a diagnosis checks out that code. Omitted when unset or malformed. The commit is read when the sensor starts in a release folder and again every minute from `schedule:run`, and kept per release folder and server. An in-place deploy (`git pull` in the same folder) can therefore send the old commit for up to a minute, and a queue worker that was not restarted sends the new commit while it still runs the old code; the usual `php artisan queue:restart` after a deploy fixes the second |
| `RUNRESQ_FINGERPRINT_KEY` | Optional secret that lets the hub group one bug the same way whatever a PII rule redacts. The sensor sends only a keyed digest of the message, never the key. Every node of one system must share the same value; changing it splits that system's open groups once. Unset: no digest is sent and the hub groups by the message it receives |
| `RUNRESQ_BUFFER_PATH` | Where the ring buffer lives (default `storage/runresq-sensor/buffer`) |
| `RUNRESQ_SENSOR_ENABLED` | `false` installs no hook (default `true`) |
| `RUNRESQ_WIDGET_PREFIX` | Route prefix of the widget relay (default `runresq`) |
| `RUNRESQ_BROWSER_ERRORS` | Browser error capture, see below (default off) |
| `RUNRESQ_WIDGET_THROTTLE` | The relay's limit per address as `requests,minutes` (default 60,1); empty switches it off |
| `RUNRESQ_REPORT_BUFFER_MAX` | Most widget reports buffered during a hub outage (default 1000) |
| `RUNRESQ_METRICS_ENABLED`, `RUNRESQ_METRICS_INTERVAL` | Host health sampling: on by default, every 60 seconds |
| `RUNRESQ_INSTANCE` | Optional name of this node in the hub |
| `RUNRESQ_METRICS_QUEUES`, `RUNRESQ_METRICS_MOUNTS` | Optional lists of queues and disk mounts to sample (at most 20 each). With no queue list on a Redis connection, the queues Horizon is set to work are read |
| `RUNRESQ_METRICS_DB_CONNECTIONS` | Extra database connections to read, by their name in `config/database.php` (at most 5). Each reading carries the connection's name as its subject; the default connection keeps none. They are read after the app's own readings, each in its own short-lived child process (`artisan runresq-sensor:db-read`, given only the connection's name) that is stopped after 5 seconds, so a database that never answers cannot hold the sampler. A connection is marked to be skipped for 10 minutes before it is read and the mark is cleared when the read works, so one that fails or hangs costs a try every 10 minutes. A `url` setting is resolved the way Laravel does. `queue:retry` on a plain Redis queue keeps the job's original `createdAt`, so a retried old job reads as old at once (Horizon does not). The same database under two names (same driver, host, port and database, the default connection included) is read once. Where the server cannot start a child process (`proc_open` disabled) these are not read, and `runresq-sensor:verify` says so |
| `RUNRESQ_REQUESTS_ENABLED` | Request timing windows for the performance view (default `true`) |
| `RUNRESQ_CHECKS_ENABLED`, `RUNRESQ_CHECKS_HOURLY` | Data checks, see below (on, but runs nothing until you add a check; every check once a day) |
| `RUNRESQ_FACTS_ENABLED`, `RUNRESQ_SLOW_QUERY_MS`, `RUNRESQ_FACTS_PACKAGES`, `RUNRESQ_FACTS_HOSTS_ALLOW` | App facts, see below (off by default; 500 ms; packages on; no extra hosts) |

Without both an endpoint and a key nothing is sent and nothing is buffered.

## The host must run `schedule:run`

Events are written to a local ring buffer first. Where the web server detaches the client before the application finishes (PHP-FPM, LiteSpeed) they are also sent right after the response; under mod_php, `artisan serve` or CGI the client would wait for that, so the sensor does not try and only the scheduler sends. A failed send leaves the event
in the buffer, and retries (30 s, doubling to 5 minutes, with up to 20 % jitter on top) are driven by the scheduled command
`runresq-sensor:flush`, which the package schedules every minute. **The application must run Laravel's scheduler
(`php artisan schedule:run` every minute)**: without it a buffered event leaves only when the next exception is captured.

Run the scheduler on every server that runs this app. If the app has its own scheduled tasks, add `onOneServer()` to them first, or every server will run them. That needs a cache all servers share. A task added with `Schedule::call()` needs `->name('...')` before `->onOneServer()`, or Laravel throws an error when it loads the schedule.

## Maintenance windows

While the hub is in a planned maintenance window it keeps accepting events and may add `data.buffer_until` (an RFC 3339 UTC instant) to a 202. The flusher then sends no further batch that round and makes its next call at that instant, or five minutes later if that is sooner, so it calls less often but never stops. A past, malformed or missing value changes nothing.

## The buffer

At most 10,000 events or 48 hours, whichever binds first; the oldest is evicted first, counted, and reported to the hub as
an overflow (dropped count and window) once the hub is reachable again. The buffer holds the scrubbed wire event and the
time it was buffered, nothing else. If the buffer cannot be written (a full disk) the event is dropped and counted in
`dropped_events`; the sensor never raises into the application.

A web firewall in front of RunRESQ may refuse one error because its text looks like SQL or a script. When something other than RunRESQ refuses a batch, its errors are sent one by one, the refused ones are tried again alone (after a minute, up to an hour apart, for 48 hours) and the others go at once. Where everything is refused, at most three requests are made a round. Only RunRESQ's own 400, 413 or 422 drops an error; on every other answer it waits, for 48 hours at most.

## Server metrics (sensor contract v4)

The package also samples the host's health once a minute (`runresq-sensor:sample`, scheduled with the flush; the same `schedule:run`): queue depth, oldest job age and failed jobs, worker heartbeat, scheduler tick, cache reachability and latency, errors per minute, load, memory, disk and the database's ping, connections and size. Each reading is a number with a name from a closed list; there is no free text, and `subject` and `instance` are identifiers only. Each server is named by `RUNRESQ_INSTANCE`, or in the hub's server list by its host name when that is unset (a host name with other characters or over 64 is not sent); each batch also carries its environment (as the error events name it) and the release the server runs (`RUNRESQ_RELEASE`, and `RUNRESQ_RELEASE_COMMIT` when it is 40 lowercase hex), so the hub can list your servers and see when a fix's commit is deployed on all your production servers. A hub that does not know these yet takes the batch without them; `RUNRESQ_METRICS_INTERVAL` (60-300 seconds, default 60) and `RUNRESQ_METRICS_ENABLED=false` control the rest. `RUNRESQ_METRICS_QUEUES` (`default,emails`) names the queues to read, one set of readings each, and `RUNRESQ_METRICS_MOUNTS` (`app=/var/www,data=/var/data`) names the disk mounts; what is sent is the name, never the path. Up to 20 of each; a malformed entry is skipped and counted in `sampler_failures`. Unset, the connection's own queue and the app's volume (`app`) are read, as before. Nothing is discovered.

The sampler never runs in a request. Every collector is isolated (a failing one costs its own metrics and a count, `sampler_failures`), the whole run has a 5 second budget, the database reads are read-only statements on the default connection (each stopped by the server after one second; the size is read once an hour; the connection count is every client connection of the server, and on MySQL and MariaDB it comes from the status table that can take the one second limit, and where that cannot be read the plain `show status` is used, so the count is never lost), and the connections named in `RUNRESQ_METRICS_DB_CONNECTIONS` are read the same way last, in a batch of their own, and a queue worker's loop writes one cache key at most every 15 seconds as its heartbeat. A metric a collector cannot read is left out, never sent as 0.

Contract fallback: events are sent on the configured major and, on a 426, resent on the next one down (3 is the floor) with the answer remembered for ten minutes; metrics are sent on major 4 only and, where the hub does not accept it, are dropped and counted as `metrics_dropped_contract`. Metrics are droppable and never touch the event buffer: a batch is queued (own directory, at most 120 batches or 2 hours) only while the event buffer holds under half its cap, otherwise it is dropped and counted; the dropped count rides in the next batch as `dropped` and is cleared only by a 2xx. A hub that refuses metrics (a 4xx other than 429) costs the sensor nothing: the batch is discarded and counted in `metrics_rejected`. **The hub must publish a platform-settings version with `sensor_contract_majors` `[4, 3]` before this version is installed**, because the package now speaks `/ingest/v4`.

## Business heartbeats and counts

Tell RunRESQ what your app must do, and it tells you when it does not. In `config/runresq-sensor.php`:

```php
'business' => [
    'heartbeats' => ['import.nightly' => 1440],                                   // must be beaten at least every 1440 minutes
    'counts' => ['orders.created' => ['per_minutes' => 60, 'at_least' => 1]],     // at least 1 an hour
],
```

In your code, when the job has run or the thing has happened:

```php
\RunResq\Sensor\RunResq::heartbeat('import.nightly');
\RunResq\Sensor\RunResq::count('orders.created');   // or count('orders.created', 3)
```

Names are letters, digits and `. _ : -` (at most 40; no part that is all digits, a UUID or a long hex string), 50 names in all; periods are 1 to 43200 minutes. A name that is not declared is ignored with one log line. The calls never throw, never wait more than 50 ms, and never touch your database: each server keeps its own small files under `storage/runresq-sensor/business`. A count with no `at_least` is only recorded. The hub judges the late or low ones and warns; it never opens a ticket for them. Deploy the hub first; an older hub simply does not see the block.

## App facts (off by default)

`RUNRESQ_FACTS_ENABLED=true` turns on a second, separate document (`POST /ingest/v4/facts`): PHP, framework and release versions, the scheduled jobs' last runs, the outside hosts the app calls (host name only) and its slow queries with every literal removed. It needs the scheduler and a hub that accepts it; an older hub answers 404 and the sensor stops asking for a day, silently. Off, nothing listens and nothing is written. [docs/facts.md](docs/facts.md) lists exactly what is sent, what never is, the cleaning rules and the JSON shape.

## Data checks

A data check is a class in your app that counts what is wrong: orders stuck in processing for a day, invoices with no customer. It answers with ONE number. Only the number, whether it ran well and when are sent; never a row, an id or a text.

```php
namespace App\DataChecks;

use RunResq\Sensor\Contracts\DataCheck;

final class StuckOrders implements DataCheck
{
    public function name(): string { return 'orders.stuck'; }

    public function description(): string { return 'Orders in processing for more than a day'; }

    public function count(): int { return \App\Models\Order::where('status', 'processing')->where('updated_at', '<', now()->subDay())->count(); }
}
```

Put the class in `app/DataChecks` (found by itself) or list it in `config/runresq-sensor.php` under `checks.classes`; at most 20. `runresq-sensor:checks` (scheduled hourly, so the host must run `schedule:run`) runs the checks that are due: once a day, or every hour for the names in `RUNRESQ_CHECKS_HOURLY` (comma separated); at most four per run, so a first start spreads over several hours. `php artisan runresq-sensor:checks --all` runs every check now, to try them.

Each check runs in a child process of its own: the database session is READ ONLY (a check that writes is refused by the database), any statement is stopped after 25 seconds by the database (PostgreSQL: a transaction-local limit; MySQL and MariaDB: the session's limit, put back afterwards), and the child is stopped after 30 seconds. A check's output is read up to 64 KB. Setting `RUNRESQ_CHECKS_ENABLED=false` after checks were on tells the hub, once, that none are declared, and it stops warning about them. A slow or broken check cannot hold up the app or the other checks. Where `proc_open` is turned off, or on Windows, a check is reported as failed and not run. `RUNRESQ_CHECKS_ENABLED=false` turns it all off. The hub tells you when a count is above 0 and when a check is not running.

## The reporter widget's relay

The widget (`resources/dist/runresq-widget.js`) never talks to the hub and never holds the key. It posts to **your** application, and the package relays the report with the
installation's key. Three routes are registered, under `RUNRESQ_WIDGET_PREFIX` (default `runresq`), with **no** `web` middleware: no session, no CSRF token and no cookie,
because the reporter is anonymous. The relay is throttled by default, 60 requests a minute per address across the three routes (`RUNRESQ_WIDGET_THROTTLE`, `requests,minutes`; empty switches it off; a value that is not `requests,minutes` falls back to 60,1; the bucket is its own, named `runresq-widget`). Behind a proxy every visitor shares the proxy's address unless the host trusts it (`TrustProxies`). More middleware, such as your own auth, goes in `runresq-sensor.widget.middleware`. With no endpoint and key, or `RUNRESQ_SENSOR_ENABLED=false`, all three answer the same 404.

| Route | What it does |
|---|---|
| `GET /runresq/runresq-widget.js` | The bundle, with `ETag: "sha256-<hex>"` and `Content-Digest`: the hash the release process names, **`shasum -a 256 packages/sensor/resources/dist/runresq-widget.js`**. Rebuild with `npm run build:widget` (a test fails when the committed file is stale). |
| `POST /runresq/report` | Validates the report (the hub's own rules), forwards it to `POST /ingest/v{n}/tickets` and answers what the hub answered. |
| `GET /runresq/config` | The hub's `GET /ingest/v{n}/config` (`locale`, `widget_enabled`), kept for 60 seconds (the hub allows 60 requests a minute per installation). |

Mount it with `RunResqWidget.mount({ endpoint: '/runresq/report', configEndpoint: '/runresq/config' })`.

- **Same origin only.** A request whose `Origin` is another host or not an `http(s)` URL, or whose `Sec-Fetch-Site` is not `same-origin`, is `403 forbidden_origin` and nothing is forwarded. The port and the scheme are not compared with the request's (behind a TLS-terminating proxy an honest page would be refused), so a page on the same host at another port, in a browser that sends no `Sec-Fetch-Site`, is not refused. No CORS header is ever sent.
- **What comes back.** The hub's 2xx and 4xx pass through (status, an integer `Retry-After`, the JSON body; no other hub header). A 5xx other than 502/503/504 is `502 {"error":"upstream_error"}`.
- **A hub that cannot be reached** (no answer, 502, 503, 504) leaves the report in the buffer under `storage/runresq-sensor/buffer/reports` (mode 0600) and answers `202 {"data":{"buffered":true}}`: no reference is promised.
  `runresq-sensor:flush` (the scheduler, as for events) delivers it later with the same `Idempotency-Key`, the reporter's address and the original submission time (`submitted_at`).
  If the buffer cannot be written, is full (`RUNRESQ_REPORT_BUFFER_MAX`, default 1000) or one address already has 20 undelivered reports, the answer is `503 {"error":"capture_failed"}`; a full buffer refuses, it never drops an older report. A report is kept at most 48 hours.
- **What the buffer holds.** The free text of a buffered report (`description`, `route`, `browser`, `release_version`) is scrubbed with the PII rules of your client (the built-ins plus the rules you set in the console) BEFORE it is written, and the contact email is encrypted with your application's key (`APP_KEY`; if the key changes, an old entry is still delivered, without its contact email). If the scrub or the encryption fails, the answer is `503 capture_failed` and nothing is buffered. The reporter's IP address is still held in the clear until the report is delivered or expires, and a report buffered by an older version of the package is delivered as it was written. The hub therefore receives `[REDACTED]` in place of matched text for a report that was delivered after an outage.
- **The reporter's address** sent to the hub is Laravel's `$request->ip()`; the package reads no forwarding header and ignores a `reporter_address` in the body. **Behind a load balancer, configure Laravel's trusted proxies**: otherwise `ip()` is the balancer's address, every reporter shares one bucket (20 reports an hour) and the hub will answer 429 to all of them.


## Browser errors (off by default)

Set `RUNRESQ_BROWSER_ERRORS=true` and the app answers `POST /runresq/error` (under the same `RUNRESQ_WIDGET_PREFIX`), and the Blade directive `@runresqBrowserErrors` prints the small script that reports a page's JavaScript errors (`error` and `unhandledrejection`) to it.
Put the directive in your layout's `<head>`, **before your own bundle**, and pass your CSP nonce if you use one: `@runresqBrowserErrors($nonce)`. With the setting off, the route does not exist (it is a plain 404) and the directive prints nothing; an environment left out of `RUNRESQ_REPORT_ENVIRONMENTS` sends nothing either.
**Deploy the hub first**: an older hub would treat a browser error as a server error.

Anyone on the internet can post to your app's address, so a browser error is never trusted like a server error:

- The route answers only a same-origin browser, only JSON of at most 10 KB in a closed shape (`message`, `name`, `stack`, `path`, `browser`), 20 a minute per address and 100 a minute for the whole app. Every answer is empty (`204` for a kept or an ignored error).
- The sensor, not the browser, sets the environment, the release and the time. The class is `Browser\<name>` from a closed list (`Error`, `TypeError`, ...), else `Browser\Error`, so a forged error can never join a server error's ticket.
- Frames are kept only for `.js .mjs .ts .vue .jsx .tsx`, with the site address and the build hash removed (`app-DhX3_a-1.js` becomes `app.js`); function names are shown but never used to group. The page is sent as the matching route's pattern (`/reset-password/{token}`), never the path; with no match, every segment is replaced (`/{x}/{x}`), so nobody can write words into a ticket title. Query strings are removed from every address in messages and stacks, then the usual scrubbing runs. "Script error.", browser extensions and ResizeObserver noise are ignored. The script sends at most 10 errors a page and never the same one twice.
- The limit per address is Laravel's `$request->ip()`: **behind a load balancer or proxy, set TrustProxies**, or every visitor shares one address and one limit of 20 a minute. A refused post (another origin) is not counted.
- Browser errors have their own small buffer (200 events) and counters, go out after the server errors, and never count in `errors.per_minute`.
- On the hub they open their own tickets, in production only, at most ten new ones per app per day, and they never start a fix by themselves.

**Limits.** The page and the app must share a domain (a frontend on another domain has to pass `/runresq/` through to the app). Minified code gives poor detail, as there are no source maps. An error whose message names a minified variable can still open a new ticket after a deploy.

## One user for php-fpm and the scheduler (or a shared group)

The sensor's disk store (`storage/runresq-sensor`) is written by php-fpm (request and facts windows) and drained by `schedule:run`. If those run as different unix users and the scheduler's user cannot read, rename or delete what fpm wrote, the drain finds nothing to do and telemetry silently stops.

Recommended: run php-fpm and the scheduler as the SAME user. Otherwise use a shared group: put both users in it, make `storage/runresq-sensor` group-owned with mode `2770` (setgid), and give php-fpm (`UMask=0007` in its unit or `umask` in the pool) and the scheduler the umask `0007`. The sensor itself never changes owners and never widens a mode beyond the owner's `0700`/`0600`.

Check it as each user: `php artisan runresq-sensor:doctor` (alias `runresq-sensor:status`) prints unix ids, modes, window counts and the drain marker, names each problem with its remedy and exits 1 on a problem. The scheduled sampler runs the same check, counts `store_unhealthy`, writes at most one fixed log line an hour (problem codes only, no path or content) and, when the facts document is enabled, reports the same problem codes (a closed list, no path, user id or content) as `health: {codes: [...]}` on the facts document whenever they change and once a day.

## Installing from a private repository

To run an unreleased build, install it from a private source: in the application's `composer.json` add a `path` repository (a checkout of this monorepo's `packages/sensor`, `options.symlink` false) or a `vcs` repository on the monorepo with a `packages/sensor` subdirectory strategy such as a split repository, then `composer require runresq/sensor:@dev`. It needs PHP 8.2+ and Laravel 11, 12 or 13 (`illuminate/*` `^11.0|^12.0|^13.0`; Laravel 10 is not supported). The service provider is discovered automatically; there is no `version` field, so Composer takes the version from the branch or tag.
