<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests;

use Rasuvaeff\OutboxPdo\OutboxSchema;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(OutboxSchema::class)]
final class OutboxSchemaTest
{
    public function givesTheStatementsOfADriver(): void
    {
        $statements = OutboxSchema::forDriver('mysql', 'jobs');

        Assert::count($statements, 4);
        Assert::string($statements[0])->contains('CREATE TABLE `jobs`');
        Assert::string(OutboxSchema::forDriver('pgsql')[0])->contains('CREATE TABLE "outbox"');
    }

    public function givesTheStatementsOfAConnection(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        Assert::same(OutboxSchema::forConnection($pdo), OutboxSchema::forDriver('sqlite'));
        Assert::same(OutboxSchema::forConnection($pdo, 'jobs'), OutboxSchema::forDriver('sqlite', 'jobs'));
    }

    public function createsTheTableAndItsIndexes(): void
    {
        $pdo = new \PDO('sqlite::memory:');

        OutboxSchema::create($pdo);
        OutboxSchema::create($pdo, 'jobs');

        $names = $pdo->query("SELECT name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);

        Assert::same($names, [
            'idx_jobs_pending',
            'idx_jobs_priority',
            'idx_jobs_processing',
            'idx_outbox_pending',
            'idx_outbox_priority',
            'idx_outbox_processing',
            'jobs',
            'outbox',
        ]);
    }

    public function rejectsAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "out box"');

        OutboxSchema::forDriver('sqlite', 'out box');
    }

    public function rejectsAnUnsupportedDriver(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Unsupported PDO driver "sqlsrv"');

        OutboxSchema::forDriver('sqlsrv');
    }
}
