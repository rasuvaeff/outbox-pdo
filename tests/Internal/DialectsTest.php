<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Internal;

use Rasuvaeff\OutboxPdo\Internal\Dialects;
use Rasuvaeff\OutboxPdo\Internal\MysqlDialect;
use Rasuvaeff\OutboxPdo\Internal\PgsqlDialect;
use Rasuvaeff\OutboxPdo\Internal\SqliteDialect;
use Rasuvaeff\OutboxPdo\Internal\TableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * The SQL each dialect emits, as text. Whether a server accepts it is the
 * Integration suite's question.
 */
#[Test]
#[Covers(Dialects::class)]
#[Covers(SqliteDialect::class)]
#[Covers(MysqlDialect::class)]
#[Covers(PgsqlDialect::class)]
final class DialectsTest
{
    public function picksTheDialectByDriverName(): void
    {
        Assert::instanceOf(Dialects::forDriver('sqlite'), SqliteDialect::class);
        Assert::instanceOf(Dialects::forDriver('mysql'), MysqlDialect::class);
        Assert::instanceOf(Dialects::forDriver('pgsql'), PgsqlDialect::class);
        Assert::instanceOf(Dialects::forConnection(new \PDO('sqlite::memory:')), SqliteDialect::class);
    }

    public function rejectsADriverItHasNoSqlFor(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "oci"');

        Dialects::forDriver('oci');
    }

    public function rejectsWhatIsNotADriverName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "int"');

        Dialects::forDriver(42);
    }

    /**
     * Only "a row with this primary key is already there" is a duplicate. Each
     * driver says it its own way, and each has neighbours that must not pass.
     *
     * @param array<int, int|string> $errorInfo
     */
    #[DataProvider('failureProvider')]
    public function tellsADuplicateKeyFromEveryOtherFailure(string $driver, array $errorInfo, string $message, bool $duplicate): void
    {
        $failure = new \PDOException($message);
        $failure->errorInfo = $errorInfo;

        Assert::same(Dialects::forDriver($driver)->isDuplicateKey($failure), $duplicate);
    }

    public static function failureProvider(): iterable
    {
        yield 'sqlite: the primary key' => ['sqlite', ['23000', 19, 'UNIQUE constraint failed: outbox.id'], 'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: outbox.id', true];
        yield 'sqlite: NOT NULL is a constraint too' => ['sqlite', ['23000', 19, 'NOT NULL constraint failed: outbox.type'], 'SQLSTATE[23000]: Integrity constraint violation: 19 NOT NULL constraint failed: outbox.type', false];
        yield 'sqlite: the words under another code' => ['sqlite', ['HY000', 1, 'UNIQUE constraint failed'], 'UNIQUE constraint failed', false];
        yield 'sqlite: the code next to it' => ['sqlite', ['23000', 18, ''], 'UNIQUE constraint failed', false];
        yield 'sqlite: the code after it' => ['sqlite', ['23000', 20, ''], 'UNIQUE constraint failed', false];
        yield 'sqlite: no details' => ['sqlite', [], 'UNIQUE constraint failed', false];
        yield 'mysql: duplicate entry' => ['mysql', ['23000', 1062, "Duplicate entry 'a' for key 'PRIMARY'"], '', true];
        yield 'mysql: the number as a string' => ['mysql', ['23000', '1062', ''], '', false];
        yield 'mysql: the error before it' => ['mysql', ['23000', 1061, ''], '', false];
        yield 'mysql: the error after it' => ['mysql', ['23000', 1063, ''], '', false];
        yield 'mysql: a foreign key violation' => ['mysql', ['23000', 1452, ''], '', false];
        yield 'mysql: no details' => ['mysql', [], '', false];
        yield 'pgsql: unique violation' => ['pgsql', ['23505', 7, 'ERROR:  duplicate key value violates unique constraint'], '', true];
        yield 'pgsql: not-null violation' => ['pgsql', ['23502', 7, ''], '', false];
        yield 'pgsql: the state as a number' => ['pgsql', [23505, 7, ''], '', false];
        yield 'pgsql: no details' => ['pgsql', [], '', false];
    }

    public function sqliteSpeaksSqlite(): void
    {
        $dialect = new SqliteDialect();

        Assert::same($dialect->quote('order'), '"order"');
        Assert::same($dialect->quoteTable(new TableName('outbox')), '"outbox"');
        Assert::same($dialect->quoteTable(new TableName('aux.outbox')), '"aux"."outbox"');
        Assert::same(
            $dialect->upsertClause(['type', 'payload']),
            'ON CONFLICT ("id") DO UPDATE SET "type" = excluded."type", "payload" = excluded."payload"',
        );
        Assert::null($dialect->skipLockedClause());
        Assert::null($dialect->skipLockedIsolation());
        Assert::same($dialect->writeLockBegin(), 'BEGIN IMMEDIATE');
        Assert::true($dialect->holdsNul());
    }

    public function mysqlSpeaksMysql(): void
    {
        $dialect = new MysqlDialect();

        Assert::same($dialect->quote('order'), '`order`');
        Assert::same($dialect->quoteTable(new TableName('outbox')), '`outbox`');
        Assert::same($dialect->quoteTable(new TableName('app.outbox')), '`app`.`outbox`');
        Assert::same(
            $dialect->upsertClause(['type', 'payload']),
            'ON DUPLICATE KEY UPDATE `type` = VALUES(`type`), `payload` = VALUES(`payload`)',
        );
        Assert::same($dialect->skipLockedClause(), 'FOR UPDATE SKIP LOCKED');
        Assert::same($dialect->skipLockedIsolation(), 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        Assert::null($dialect->writeLockBegin());
        Assert::true($dialect->holdsNul());
    }

    public function pgsqlSpeaksPostgresql(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same($dialect->quote('order'), '"order"');
        Assert::same($dialect->quoteTable(new TableName('outbox')), '"outbox"');
        Assert::same($dialect->quoteTable(new TableName('app.outbox')), '"app"."outbox"');
        Assert::same(
            $dialect->upsertClause(['type', 'payload']),
            'ON CONFLICT ("id") DO UPDATE SET "type" = excluded."type", "payload" = excluded."payload"',
        );
        Assert::same($dialect->skipLockedClause(), 'FOR UPDATE SKIP LOCKED');
        Assert::null($dialect->skipLockedIsolation());
        Assert::null($dialect->writeLockBegin());
        Assert::false($dialect->holdsNul());
    }

    public function sqliteSchemaNamesTheDatabaseOnTheIndex(): void
    {
        $dialect = new SqliteDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('outbox')), 1), [
            'CREATE INDEX "idx_outbox_pending" ON "outbox" ("status", "type", "created_at")',
            'CREATE INDEX "idx_outbox_processing" ON "outbox" ("status", "claimed_at")',
            'CREATE INDEX "idx_outbox_priority" ON "outbox" ("status", "priority" DESC, "created_at")',
        ]);
        Assert::same(\array_slice($dialect->schema(new TableName('aux.jobs')), 1), [
            'CREATE INDEX "aux"."idx_aux_jobs_pending" ON "jobs" ("status", "type", "created_at")',
            'CREATE INDEX "aux"."idx_aux_jobs_processing" ON "jobs" ("status", "claimed_at")',
            'CREATE INDEX "aux"."idx_aux_jobs_priority" ON "jobs" ("status", "priority" DESC, "created_at")',
        ]);
        Assert::same($this->squash($dialect->schema(new TableName('aux.jobs'))[0]), 'CREATE TABLE "aux"."jobs" ('
            . ' "id" varchar(255) NOT NULL PRIMARY KEY, "type" varchar(255) NOT NULL, "payload" text NOT NULL,'
            . ' "status" varchar(16) NOT NULL, "created_at" varchar(30) NOT NULL, "attempts" integer NOT NULL DEFAULT 0,'
            . ' "last_attempt_at" varchar(30), "aggregate_id" varchar(255), "claimed_by" varchar(64),'
            . ' "claimed_at" varchar(30), "priority" smallint NOT NULL DEFAULT 0 )');
    }

    public function mysqlSchemaWidensThePayloadAndComparesKeysByteForByte(): void
    {
        $dialect = new MysqlDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('app.jobs')), 1), [
            'CREATE INDEX `idx_app_jobs_pending` ON `app`.`jobs` (`status`, `type`, `created_at`)',
            'CREATE INDEX `idx_app_jobs_processing` ON `app`.`jobs` (`status`, `claimed_at`)',
            'CREATE INDEX `idx_app_jobs_priority` ON `app`.`jobs` (`status`, `priority` DESC, `created_at`)',
        ]);
        Assert::same(\array_slice($dialect->schema(new TableName('outbox')), 1), [
            'CREATE INDEX `idx_outbox_pending` ON `outbox` (`status`, `type`, `created_at`)',
            'CREATE INDEX `idx_outbox_processing` ON `outbox` (`status`, `claimed_at`)',
            'CREATE INDEX `idx_outbox_priority` ON `outbox` (`status`, `priority` DESC, `created_at`)',
        ]);
        Assert::same($this->squash($dialect->schema(new TableName('app.jobs'))[0]), 'CREATE TABLE `app`.`jobs` ('
            . ' `id` varbinary(255) NOT NULL PRIMARY KEY, `type` varbinary(255) NOT NULL, `payload` longtext NOT NULL,'
            . ' `status` varchar(16) NOT NULL, `created_at` varchar(30) NOT NULL, `attempts` int NOT NULL DEFAULT 0,'
            . ' `last_attempt_at` varchar(30), `aggregate_id` varbinary(255), `claimed_by` varchar(64),'
            . ' `claimed_at` varchar(30), `priority` smallint NOT NULL DEFAULT 0 )');
    }

    public function pgsqlSchemaKeepsTheIndexNameUnqualified(): void
    {
        $dialect = new PgsqlDialect();

        Assert::same(\array_slice($dialect->schema(new TableName('app.jobs')), 1), [
            'CREATE INDEX "idx_app_jobs_pending" ON "app"."jobs" ("status", "type", "created_at")',
            'CREATE INDEX "idx_app_jobs_processing" ON "app"."jobs" ("status", "claimed_at")',
            'CREATE INDEX "idx_app_jobs_priority" ON "app"."jobs" ("status", "priority" DESC, "created_at")',
        ]);
        Assert::same(\array_slice($dialect->schema(new TableName('outbox')), 1), [
            'CREATE INDEX "idx_outbox_pending" ON "outbox" ("status", "type", "created_at")',
            'CREATE INDEX "idx_outbox_processing" ON "outbox" ("status", "claimed_at")',
            'CREATE INDEX "idx_outbox_priority" ON "outbox" ("status", "priority" DESC, "created_at")',
        ]);
        Assert::same($this->squash($dialect->schema(new TableName('app.jobs'))[0]), 'CREATE TABLE "app"."jobs" ('
            . ' "id" varchar(255) NOT NULL PRIMARY KEY, "type" varchar(255) NOT NULL, "payload" text NOT NULL,'
            . ' "status" varchar(16) NOT NULL, "created_at" varchar(30) NOT NULL, "attempts" integer NOT NULL DEFAULT 0,'
            . ' "last_attempt_at" varchar(30), "aggregate_id" varchar(255), "claimed_by" varchar(64),'
            . ' "claimed_at" varchar(30), "priority" smallint NOT NULL DEFAULT 0 )');
    }

    private function squash(string $sql): string
    {
        return (string) preg_replace('/\s+/', ' ', $sql);
    }
}
