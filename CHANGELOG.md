# Changelog

## 0.4.5 (2026-12-24)

A privacy release: 0.4.4 with this fix and nothing else. No setting and no data format changes, so update with `composer update runresq/sensor`.

**What could leave your server before.** A database error can repeat what your app gave the database, and parts of that were sent with the error: everything after the first line of SQL written over several lines, a duplicate or rejected value the database quoted back, and, in the opt-in SQL breadcrumbs, double-quoted values and parts of values behind a backslash or a `#` comment.

**What is removed now**, on your server, before anything is sent: everything in the query from the point where a value can first stand, also over several lines; the values a database quotes, and names it cannot be sure are names (an unknown column, for example); PostgreSQL's `CONTEXT:` lines; and in breadcrumbs dollar-quoted and double-quoted values; where a statement can be read two ways, only what stands before its first quoted text is kept. Names of tables and constraints stay where the sentence shows they are names.

**After the update** some errors open one new ticket, once: SQL written over several lines, SQL with a function call or a selected value before its first condition, errors naming a column that does not exist, and other database errors that quote something. The old ticket gets no more events and can be closed. A query written on one line with its values after `where`, `values` or `set` keeps its ticket. With `RUNRESQ_FINGERPRINT_KEY` set, no error changes ticket.

Errors already sent are not changed by this update.

## 0.4.4 (2026-12-24)

A privacy release: 0.4.3 with these fixes and nothing else. No setting and no data format changes, so update with `composer update runresq/sensor`.

- Security: an app behind HTTP Basic auth sent the password with every error event, as the request header `php-auth-pw` (and the name as `php-auth-user`). Any header whose name says it carries a credential now has its value removed on your server, including in events still waiting to be sent. Change a Basic auth password that may have been sent.
- Removed now as well: fields named `passwd`, `pwd`, `passphrase`, `private_key`, `access_key`, `cvv` or `cvc`, the spellings of a card number, Basic and Digest login fields (`PHP_AUTH_PW`, `HTTP_AUTHORIZATION`, `auth_pass`), and a card number sent as the value of a field named `card`.
- Privacy: a long value or error message was cut to its size limit first and cleaned after, so an email address, number or password lying across the cut could keep its first half. It is cleaned first now.
- A new install now fetches your privacy rules before its first events are sent, and events already waiting are cleaned with the rules on their way out.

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
