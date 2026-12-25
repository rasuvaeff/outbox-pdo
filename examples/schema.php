<?php

declare(strict_types=1);

/**
 * Prints the DDL of the outbox table for every supported database, ready to
 * paste into a migration.
 *
 * Usage: php examples/schema.php [table]
 */

use Rasuvaeff\OutboxPdo\OutboxSchema;

require dirname(__DIR__) . '/vendor/autoload.php';

$table = $argv[1] ?? 'outbox';

foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL and MariaDB', 'pgsql' => 'PostgreSQL'] as $driver => $title) {
    echo "-- {$title}\n";

    foreach (OutboxSchema::forDriver($driver, $table) as $statement) {
        echo $statement, ";\n";
    }

    echo "\n";
}
