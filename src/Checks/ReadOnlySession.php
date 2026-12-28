<?php

declare(strict_types=1);

namespace RunResq\Sensor\Checks;

use Illuminate\Database\Connection;
use RunResq\Sensor\Metrics\Collectors\DatabaseCollector;

/**
 * What the child of a data check does to its database session BEFORE the check's first query: a limit on any statement ({@see CheckRunner::SESSION_SECONDS}) and a transaction that is READ ONLY, so a check that writes
 * is refused by the database itself. PostgreSQL: `BEGIN`, `SET TRANSACTION READ ONLY`, then `SET LOCAL statement_timeout` (gone with the transaction, so a pooler cannot carry it to another client). MySQL: `max_execution_time` (milliseconds; session, put back by {@see self::end()}) and
 * `SET TRANSACTION READ ONLY` (the next transaction only). MariaDB: `max_statement_time` (seconds) and the same. The transaction is ALWAYS rolled back ({@see self::end()}). Any other driver is not run: a check without a limit and a read-only
 * guarantee is not run at all.
 */
final class ReadOnlySession
{
    public static function begin(Connection $db, int $seconds = CheckRunner::SESSION_SECONDS): bool
    {
        $driver = $db->getDriverName();
        if ($driver === 'pgsql') {
            // SET LOCAL: the limit lasts for this transaction only, so it cannot stay on a connection a transaction-mode pooler hands to someone else.
            $db->beginTransaction();
            $db->statement('SET TRANSACTION READ ONLY');
            $db->statement('SET LOCAL statement_timeout = '.($seconds * 1000));

            return true;
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $db->statement('SET SESSION '.self::limit($db, $seconds));
            $db->statement('SET TRANSACTION READ ONLY'); // the next transaction only: nothing of it stays on the session
            $db->beginTransaction();

            return true;
        }

        return false;
    }

    public static function end(Connection $db): void
    {
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                $db->statement('SET SESSION '.(DatabaseCollector::isMariaDb($db) ? 'max_statement_time' : 'max_execution_time').' = DEFAULT'); // MySQL has no transaction-local limit: put the session's back
            } catch (\Throwable) {
                // a dead connection has nothing left to reset
            }
        }
    }

    private static function limit(Connection $db, int $seconds): string
    {
        return DatabaseCollector::isMariaDb($db) ? 'max_statement_time = '.$seconds : 'max_execution_time = '.($seconds * 1000);
    }
}
