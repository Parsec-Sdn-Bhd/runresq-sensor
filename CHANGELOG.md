# Changelog

## 0.5.0 (2026-12-29)

- A database copy that is delayed on purpose no longer alerts for as long as it runs. MySQL and MariaDB (`SOURCE_DELAY`) report the part of the lag beyond the delay; PostgreSQL (`recovery_min_apply_delay`) reports no lag figure while a delay is set. A stopped copy is still reported.

**Values in database errors no longer leave your server** (also released on their own as 0.4.5):

- A database error can repeat what your app gave the database. No longer sent: everything in the query after the point where a value can first stand (also over several lines); what the database quotes back (a duplicate or rejected value, an unknown column name); PostgreSQL's `CONTEXT:` lines; and double-quoted values in the opt-in SQL breadcrumbs. A database error is known by its class (also the class of what caused it) or by its wording; in one, quoted text is removed unless the whole sentence shows it is a name, such as `relation "users" does not exist` or `for key 'users_email_unique'`.
- The opt-in SQL breadcrumbs: a backslash before a quote, a `#` comment or a double-quoted value could let part of a value through. Where a statement can be read two ways, only what stands before its first quoted text is kept now.
- After the update, some errors open one new ticket, once: SQL written over several lines, SQL with a function call or a selected value before its first condition, PostgreSQL errors with a `CONTEXT:` line, errors naming a column that does not exist, and other database errors that quote something. The old ticket gets no more events and can be closed. A query written on one line with its values after `where`, `values` or `set` keeps its ticket. With `RUNRESQ_FINGERPRINT_KEY` set, no error changes ticket.

**Privacy and security** (also released on their own as 0.4.4):

- Privacy: a long value or error message was cut to its size limit first and cleaned after, so an email address, number or password lying across the cut could keep its first half. It is cleaned first now, in the browser error capture too.
- On a disk that cannot lock files (some network disks) request timings were never recorded. They are now.
- An app behind HTTP Basic auth sent the password with every error event, as the request header `php-auth-pw` (and the name as `php-auth-user`). Any header whose name says it carries a credential now has its value removed on your server, including in events still waiting to be sent. Change a Basic auth password that may have been sent.
- Removed now as well: fields named `passwd`, `pwd`, `passphrase`, `private_key`, `access_key`, `cvv` or `cvc`, the spellings of a card number, Basic and Digest login fields (`PHP_AUTH_PW`, `HTTP_AUTHORIZATION`, `auth_pass`), and a card number sent as the value of a field named `card`.
- A new install fetches your privacy rules before its first events are sent, and events already waiting are cleaned with the rules on their way out.

**Upgrading from 0.4.x.** Deploy the hub first, then `composer require runresq/sensor:^0.5.0`. Nothing breaks if the order is reversed: a hub that does not know the new keys gets each batch or facts document again without them, and the sensor tries the new keys again an hour later. No config needs changing; the new settings are all optional:

- The database's ping, connection count and size each stop after one second on the server and fail alone (they are no longer read without a limit every minute). The size is read once an hour. The connection count is now every client connection of the server, not only this database's (MySQL: from `performance_schema.global_status`, MariaDB: from `information_schema.global_status` under `max_statement_time`, and `show status` where neither can be read, so the count is never lost). New setting `RUNRESQ_METRICS_DB_CONNECTIONS` (up to 5 connection names): each is read last, in a batch of its own, with a 2 second connection limit and skipped for 10 minutes after a failure; its readings carry the connection's name as the subject. The error-rate baseline (`error-rate-<hash>.json`) is now kept for each server, so servers sharing one storage folder no longer overwrite each other's.
- The oldest waiting job is the oldest job that is due and not being worked: a job delayed for a week is no longer old the moment it is due, and a queue that was read and has nothing waiting sends 0, so an age alert can close. On Redis the age counts from the job's due time (its creation time plus its delay); a job tried before, or one that carries no time, sends nothing. One failing queue reading no longer loses the others. With no `RUNRESQ_METRICS_QUEUES` on a Redis connection, the queues Horizon is set to work are read (up to 20).
- The scheduled flush, sample and facts commands now hold an overlap lock of this server's own (named by `RUNRESQ_INSTANCE`, else the host name). Before, the lock had the same name on every server, so with a cache the servers share they blocked each other and a server killed mid-run held the rest off for up to five minutes. The request folder is now drained by one process at a time (a non-blocking lock beside it), because servers sharing a storage folder no longer share the scheduler's lock: two drains at once counted the same requests twice.
- `RUNRESQ_REPORT_ENVIRONMENTS`: send error events only from the environments listed (e.g. `production`). Leave it unset to keep sending from every environment.
- `RUNRESQ_RELEASE` and `RUNRESQ_RELEASE_COMMIT`: the release each server runs and its full 40-character commit, so the hub can list your servers' releases and record a fix's deploy on its own. Set them from your deploy (for example `RUNRESQ_RELEASE_COMMIT=$(git rev-parse HEAD)`).
- Without `RUNRESQ_INSTANCE`, each server shows in the hub's server list under its host name; set `RUNRESQ_INSTANCE` when you want a name of your own.
- The new database readings use the app's own database user: what that user may not see is not counted.

**Changes.**

- A healthy app logged "its disk store cannot be used by this user (windows_stuck)" every hour, a few hours after its first request. The sensor took a lock file of its own for old data. The warning now appears only when request timings really cannot be removed.
- A deploy that gives the sensor's folder to another user (`chown -R` on `storage`) no longer stops request timings and app facts for good two hours later. The sensor could write there but could not renew its own time marker, and the doctor said OK.
- An error whose trace passes through an anonymous class, such as a migration, reaches the hub. Its name is sent without the zero byte and the file path PHP puts in it. Before, the hub refused the whole error.
- An error or a report is given up only when RunRESQ itself refuses it (400, 413 or 422). Before, any refusal dropped it, also one from a proxy, a firewall or a sign-in page in between. It is now kept for another try, for up to 48 hours.
- An error that something on the way refuses, such as a web firewall, no longer holds the others back.
- The report widget says a report was sent only when RunRESQ confirmed it. A sign-in page or a proxy in between shows as a failure, so the person can try again.
- "RunRESQ did not accept the API key" is said only when RunRESQ said so, not for a firewall's 403.
- With facts on, requests and jobs that wrote a slow query, outside call or scheduled run at the start of a five-minute window could wipe each other's lines. None is lost now; where the file cannot be begun within a few milliseconds, the line is dropped and counted.
- A request no longer waits for another to begin a new five-minute timings file: after a few milliseconds its line is dropped and counted, so a stuck lock cannot hold requests up.
- Business heartbeats and counts: declare names in the new `business` config (`heartbeats`: name => minutes; `counts`: name => minutes or `['per_minutes', 'at_least']`) and call `RunResq::heartbeat('name')` and `RunResq::count('name')` from your code. Every metrics batch carries a `business` block (empty lists when nothing is declared); each server keeps its own heartbeat times and counts in files (a 50 ms lock wait at most; nothing is written to your database), counts move into a batch only when it is saved and come back when it is not. An undeclared name is ignored with one log line, and a bad declaration is left out and counted as a sampler failure. A hub that does not know the block gets the batch again without it and is not offered the block for an hour. Needs the newer hub; deploy the hub first.
- Database stats: three more readings on the default connection (pgsql, mysql, mariadb): `db.connections_max` (the server's connection limit), `db.long_queries` (active statements running longer than 30 seconds) and `db.locks_waiting` (sessions waiting on a lock: on Postgres a heavyweight lock wait, on MySQL and MariaDB an InnoDB row-lock wait). Each read is capped at one second by the database server and a failure costs only that reading. Counts cover what the app's database user may see.
- With facts on, the daily facts document lists the ten largest tables (`db_tables`: name and size in bytes, data plus indexes), read once a day with a two-second cap.
- Beside it, the daily document names the default connection's database driver (`db_driver`: `mysql`, `mariadb`, `pgsql` or `sqlite`; the name only, never a host, a database name or a credential), so the hub can test a fix against the same kind of database. It is sent and left out together with `db_tables`.
- Needs a hub that knows them; deploy the hub first. Against an older hub nothing is lost: the sensor resends the batch (or keeps the document) without the new readings and leaves them out for an hour before trying again. No config change; the contract version is unchanged.
- New optional `RUNRESQ_REPORT_ENVIRONMENTS` (comma separated, e.g. `production`). When it is set, the sensor sends error events only from the listed environments (by `RUNRESQ_ENVIRONMENT`, else `APP_ENV`), so you can cut staging traffic. When it is unset or empty, nothing changes: errors are sent from every environment and the hub decides which open tickets (production and the environments your support team switched on). Readings, app facts and the `runresq-sensor:verify` test event are always sent from every environment.
- The report widget's relay now tells the hub its environment (`environment_name`, the same name the error events carry), on every report including buffered ones: a report from an environment that opens no tickets is refused by the hub like a report to a disabled widget.
- The commit the app runs is read from the app's own `.git` when `RUNRESQ_RELEASE_COMMIT` is not set (a folder or a worktree file, a detached HEAD, loose or packed refs; file reads only, never the `git` program, never a parent folder). It is read when the sensor first starts in a release folder and again from the scheduled flush, and kept in `storage/runresq-sensor/release-commit-<hash>.json`, one file for each release folder on each server (files not written for 30 days are removed); errors and batches send the kept value, so `.git` is never read while an error is being handled. The same commit goes on error events and metrics batches. When both exist the setting wins, and `php artisan runresq-sensor:verify` warns if they differ or if no commit is known at all. An app deployed as an archive with no `.git` still needs `RUNRESQ_RELEASE_COMMIT`.
- A hub's refusal of a batch no longer costs the server its environment. Optional parts are taken off cumulatively, newest first (the gated database readings, the request counts, and the server's environment, host name and release last), and only the part removed last is left out for an hour. A batch the hub refuses even with all of them off is dropped and nothing is remembered. A batch with a bad sample therefore never makes a staging server look like production. A requests-only batch is not emptied by removing `requests`: the server's identity is tried next, and `requests` is remembered as refused only if the hub still refuses it.
- The daily part of the facts document (packages, the largest tables, the database driver) now has its own clock: it arrives every 24 hours even when a document leaves every five minutes. If the hub refuses it, the document goes again at once without it and the daily part is tried again an hour later. The database driver is sent even when the table list could not be read. A document the hub refuses even with every optional part removed also holds the daily part for an hour, so a hub that refuses everything costs one send a minute and one table listing an hour.
- Each metrics batch now carries an optional `runtime` block, `{php, db_driver}`: the app's own PHP version and database driver name, so the hub's fix sandbox can run the same ones. Each facts document now carries `environment`, the name the error events carry. A hub that does not know either key gets the batch or document again without it and is not asked for an hour: the runtime goes first, the environment last of all, so a refusal never files staging under production. Needs the newer hub; deploy the hub first.
- A once-a-day local warning is no longer repeated at every dropped facts document.
- Browser error capture, off by default (`RUNRESQ_BROWSER_ERRORS=true`): the route `POST /runresq/error`, the Blade directive `@runresqBrowserErrors($nonce)` and a small script (`resources/dist/runresq-browser.js`, about 1 KB) that reports a page's JavaScript errors. Browser errors never count in the error rate, have a small buffer of their own and go out after the server errors; the hub opens their tickets in production only, at most ten a day per app, and never starts a fix by itself. See the README. Needs the newer hub; deploy the hub first.
- Each metrics batch now carries an optional `release` block, `{version, commit}`: the release this server runs (`RUNRESQ_RELEASE`, `unknown` when unset) and its 40-character lowercase commit (`RUNRESQ_RELEASE_COMMIT`, `null` when unset or malformed), left out when neither is set; and its `environment` (the name the error events carry: `RUNRESQ_ENVIRONMENT`, else `APP_ENV`). The hub lists each server's release and, when every live production server runs a commit that contains a merged fix, records the deploy itself. Deploy order does not matter: a hub that refuses these keys gets the batch again at once without them, and they are left out for an hour before the sensor tries again.
- When `RUNRESQ_INSTANCE` is unset, the batch carries the server's host name as `hostname` (when it is letters, digits and `. _ : / -`, at most 64 characters), for the hub's server list only. No `instance` is sent in that case, as before, so your health checks keep their names.

**Also in this release** (added after the 2026-12-18 draft of these notes; 0.5.0 was never published before this).

- `runresq-sensor:verify` now always names the commit it reports to the hub and where it came from (the setting or the app's `.git`), with the reminder that, if `RUNRESQ_RELEASE_COMMIT` is set, it must be updated on every deploy: a deploy that leaves it unchanged is never seen.
- Database statistics: the running totals of deadlocks, cache hits and cache reads (PostgreSQL `pg_stat_database`; MariaDB `Innodb_deadlocks`; MySQL `innodb_metrics` and the buffer pool counters), read from the app's own database user. What that user may not see is not read, and a read the server refuses is not tried again for a day.
- Replicas: when `database.connections.<default>.read.host` lists read hosts, each is asked once a minute (2 seconds to connect, its own short connection, read after everything else) for its lag and whether it has stopped. A host that is not a replica says nothing. The hub sees `replica-1`, `replica-2` in the order of your config, never the host names.
- Index hints on the daily facts document: indexes no query has used for at least 30 days (never a primary key or unique index, never a small table) and, on PostgreSQL, foreign keys with no index. Names only, at most 20. An index is named only after the sensor itself has seen it for 30 days (a new index never carries the older statistics date); MySQL and MariaDB are read through the same view, non-unique indexes only.
- Data checks: classes in `app/DataChecks` that implement `RunResq\Sensor\Contracts\DataCheck` answer with one count; `runresq-sensor:checks` (hourly) runs the due ones, each in a child process with a read-only database transaction, a 25 second statement limit and a 30 second stop. The metrics batch carries a `checks` block (the declared names and intervals, and each run once: outcome, time, duration, the count of an ok run), with its own refusal memory so a hub that does not take it costs nothing else. `RUNRESQ_CHECKS_ENABLED`, `RUNRESQ_CHECKS_HOURLY`. The PostgreSQL limit is `SET LOCAL` (gone with the transaction, safe behind a transaction pooler); MySQL and MariaDB set the session limit and put it back. A child's output is read up to 64 KB, more is a failed run. The state file is locked while it is changed. The hourly command runs in the background. Switching `RUNRESQ_CHECKS_ENABLED` off sends an empty `checks` block for a day, so the hub retires the checks instead of warning that they do not run.
- The daily package list now holds up to 1000 packages (it was 300), each package Composer lists only for development carries `"dev": true`, and the document carries `packages_total`, the number of packages the app held before the cut. The hub uses the list to warn about packages a public security advisory covers (the hub does the matching; the app sends names and versions only, as before). A hub that does not know the new keys refuses the daily part: the sensor then sends it once more in the old shape (300 rows, no new keys) before holding it back. Deploy the hub first. No config change.

## 0.4.5 (2026-12-24)

A privacy release: 0.4.4 with this fix and nothing else. No setting and no data format changes, so update with `composer update runresq/sensor`.

**What could leave your server before.** A database error can repeat what your app gave the database, and parts of that were sent with the error: everything after the first line of SQL written over several lines, a duplicate or rejected value the database quoted back, and, in the opt-in SQL breadcrumbs, double-quoted values and parts of values behind a backslash or a `#` comment.

**What is removed now**, on your server, before anything is sent: everything in the query from the point where a value can first stand, also over several lines; the values a database quotes, and names it cannot be sure are names (an unknown column, for example); PostgreSQL's `CONTEXT:` lines; and in breadcrumbs dollar-quoted and double-quoted values; where a statement can be read two ways, only what stands before its first quoted text is kept. Names of tables and constraints stay where the sentence shows they are names.

**After the update** some errors open one new ticket, once: SQL written over several lines, SQL with a function call or a selected value before its first condition, errors naming a column that does not exist, and other database errors that quote something. The old ticket gets no more events and can be closed. A query written on one line with its values after `where`, `values` or `set` keeps its ticket. With `RUNRESQ_FINGERPRINT_KEY` set, no error changes ticket.

Errors already sent are not changed by this update.

## 0.4.4 (2026-12-24)

A privacy release: 0.4.3 with the fixes listed first under 0.5.0, and nothing else.

## 0.4.3

- `runresq-sensor:verify` now warns, and still exits 0, when the Laravel scheduler has not run the sensor in the last 2 minutes (or has never run it): the test event only proves the hub can be reached, and without `schedule:run` every minute the sensor sends no readings. It is not checked when metrics are switched off.

## 0.4.2

- `runresq-sensor:verify` now tells the hub the address this app says it lives at (`APP_URL`), so the console can suggest it as an uptime-check target. Only a public web address is sent, as its origin (`https://host`); a development address (localhost, a private IP, `.test`/`.local`, a name without a dot), a user name in the URL, or anything that is not http(s) is never sent. The hub checks it again and only ever shows it as a suggestion; it is never requested automatically. No config change; the contract version is unchanged.
- The report widget now shows visible field labels ("What went wrong?" and "Your email (optional)", in Bahasa Melayu "Apa yang tidak kena?" and "E-mel anda (pilihan)"), and its email hint ends "…the report still reaches your support team." (BM "…sampai kepada pasukan sokongan anda."). The bundled `runresq-widget.js` is rebuilt.
- **Https only (security).** The sensor now sends its API key and events only to an `https://` endpoint. An endpoint that is not https (a local loopback address is the one exception) is treated as "no answer": nothing is sent, and the events stay in the local buffer. Before, an `http://` endpoint received the key in clear text. If your `RUNRESQ_ENDPOINT` starts with `http://`, change it to `https://`.
- Secrets that appear inside an exception message (a connection string, a key, a token) are scrubbed on the client before anything is buffered or sent; the hub redacts the stored text again.
- The report widget's relay is throttled by default, 60 requests a minute per address. Set `RUNRESQ_WIDGET_THROTTLE` (`requests,minutes`) to change it, or leave it empty to switch it off when your host already throttles in its own middleware.
- The report widget shows an invalid optional email as its own error beside the email field, instead of the generic line.
- The report buffer removes orphaned temporary files older than an hour (a write cut off between its temporary file and the rename used to leave reporter text behind).
- After the host response is sent, the sensor now spends at most 3 seconds (was 10) delivering the backlog, so a slow hub holds a PHP worker for less time; the scheduled command still works through the backlog.
- Requests that meet an expired request-counting slot at the same moment no longer wipe each other's lines.

## 0.4.1

- The package is now `runresq/sensor` on Packagist (was `parsec/runresq-sensor`, now abandoned in its favour). No code change: same namespace, commands, config and env keys.
- Switching: `composer remove parsec/runresq-sensor && composer require runresq/sensor:^0.4.1`. Nothing else changes.

## 0.4.0

- Renamed from `parsec/agentdesk-sensor` to `parsec/runresq-sensor` (the product is now RunRESQ). No behaviour change.
- Namespace `RunResq\Sensor`, commands `runresq-sensor:*`, config file `config/runresq-sensor.php`, env keys `RUNRESQ_*`, headers `X-RunResq-*`.
- Upgrading from 0.3.x: `composer remove parsec/agentdesk-sensor`, `composer require parsec/runresq-sensor:^0.4.0`, rename the `AGENTDESK_*` keys in `.env` to `RUNRESQ_*`, and re-publish the config. Needs a hub on the same release.

## 0.3.2

- `php artisan agentdesk-sensor:verify`: sends the handshake and one test event, so the hub's onboarding Verify step can complete. Run it once after setting the env keys.

## 0.3.1

- Comment and documentation tidy; no behaviour change.

## 0.3.0

- Laravel 11, 12 and 13 supported (`illuminate/*` `^11.0|^12.0|^13.0`), PHP 8.2 or later.
- Captures uncaught exceptions, scrubs personal data on the client, buffers locally and sends to the hub's ingest contract (majors 4 and 3).
- Host metrics and request timing windows; optional app facts (off by default).
- Widget relay with a write-ahead report buffer.
- `agentdesk-sensor:doctor` checks the sensor's disk store as the current user.
