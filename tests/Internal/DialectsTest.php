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
