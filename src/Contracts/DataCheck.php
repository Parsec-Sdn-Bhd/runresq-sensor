<?php

declare(strict_types=1);

namespace RunResq\Sensor\Contracts;

/**
 * One check of the app's own data, run by the sensor on a schedule: "orders stuck in processing for more than a day". It answers with ONE COUNT, how many records are wrong, and nothing else: the sensor sends the count, never a
 * row, an id or a text. Put the class in `app/DataChecks` (found by itself) or list it in `config/runresq-sensor.php` under `checks.classes`. The sensor runs it in a child process with a read-only database transaction, a
 * time limit on the statement and a hard stop, so a slow query cannot hurt the app; a check that writes is refused by the database.
 */
interface DataCheck
{
    /** A short name, letters, digits and . _ : - only, starting with a letter, at most 40 characters, such as `orders.stuck`. It must not change: it is how the hub knows the check. */
    public function name(): string;

    /** One line for the people who read it: what a count above zero means. It stays in the app and is not sent. */
    public function description(): string;

    /** How many records are wrong. 0 is healthy. Run a plain `count(*)` query: anything that returns a row's content is not sent. */
    public function count(): int;
}
