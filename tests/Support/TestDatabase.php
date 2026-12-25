<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Support;

use Rasuvaeff\OutboxPdo\OutboxSchema;

/**
 * The database the Integration suite runs on: `OUTBOX_TEST_DB` names a live
 * `mysql`, `mariadb` or `pgsql` server; without it the suite runs on a SQLite
 * file, which two connections and several processes can share.
 */
final class TestDatabase
{
    public static function name(): string
    {
        $database = getenv('OUTBOX_TEST_DB');

        return \in_array($database, ['mysql', 'mariadb', 'pgsql'], strict: true) ? $database : 'sqlite';
    }

    public static function hasSkipLocked(): bool
    {
        return self::name() !== 'sqlite';
    }

    /**
     * @return array{string, ?string, ?string} DSN, user, password
     */
    public static function credentials(): array
    {
        return match (self::name()) {
            'mysql' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=outbox', getenv('OUTBOX_TEST_MYSQL_PORT') ?: '3306'), 'root', 'outbox'],
            'mariadb' => [sprintf('mysql:host=127.0.0.1;port=%s;dbname=outbox', getenv('OUTBOX_TEST_MARIADB_PORT') ?: '3307'), 'root', 'outbox'],
            'pgsql' => [sprintf('pgsql:host=127.0.0.1;port=%s;dbname=outbox', getenv('OUTBOX_TEST_PGSQL_PORT') ?: '5432'), 'postgres', 'outbox'],
            default => ['sqlite:' . sys_get_temp_dir() . '/outbox-pdo-' . getmypid() . '.sqlite', null, null],
        };
    }

    public static function connect(): \PDO
    {
        return self::open(...self::credentials());
    }

    public static function open(string $dsn, ?string $user, ?string $password): \PDO
    {
        // seconds a SQLite writer waits for another one; ignored elsewhere
        return new \PDO($dsn, $user, $password, [\PDO::ATTR_TIMEOUT => 30]);
    }

    /**
     * A connection to an empty outbox table.
     */
    public static function fresh(string $table = 'outbox'): \PDO
    {
        $pdo = self::connect();
        $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        OutboxSchema::create($pdo, $table);

        return $pdo;
    }
}
