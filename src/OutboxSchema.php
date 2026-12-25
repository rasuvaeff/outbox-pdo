<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo;

use Rasuvaeff\OutboxPdo\Internal\Dialects;
use Rasuvaeff\OutboxPdo\Internal\TableName;

/**
 * The DDL of the outbox table, ready to run or to paste into a migration of
 * whatever tool the application already uses. The package runs no migrations
 * of its own.
 *
 * The table is the one `rasuvaeff/yii3-outbox-db` creates, so both storages
 * can work on the same rows.
 *
 * @api
 */
final readonly class OutboxSchema
{
    /**
     * The statements for the database behind the connection.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forConnection(\PDO $pdo, string $table = 'outbox'): array
    {
        return Dialects::forConnection($pdo)->schema(new TableName($table));
    }

    /**
     * The statements for a PDO driver name: `sqlite`, `mysql` (MySQL and
     * MariaDB) or `pgsql`.
     *
     * @return non-empty-list<non-empty-string>
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function forDriver(string $driver, string $table = 'outbox'): array
    {
        return Dialects::forDriver($driver)->schema(new TableName($table));
    }

    /**
     * Creates the table and its indexes. Not idempotent: a second call fails
     * on the existing table.
     *
     * @throws \InvalidArgumentException for an unsupported driver or an invalid table name
     */
    public static function create(\PDO $pdo, string $table = 'outbox'): void
    {
        foreach (self::forConnection($pdo, $table) as $statement) {
            $pdo->exec($statement);
        }
    }
}
