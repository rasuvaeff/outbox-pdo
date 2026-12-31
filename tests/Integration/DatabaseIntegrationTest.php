<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Integration;

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxPdo\Tests\Support\TestDatabase;
use Rasuvaeff\OutboxTesting\ManageableStorageScenario;
use Rasuvaeff\OutboxTesting\StorageContract;
use Rasuvaeff\OutboxTesting\StorageScenario;
use Testo\Assert;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The storage on a live database: the contract, the transaction the
 * application records in, row locking, and several processes claiming one
 * queue. `OUTBOX_TEST_DB` selects MySQL, MariaDB or PostgreSQL; without it
 * the suite runs on a SQLite file.
 */
#[Test]
#[CoversNothing]
final class DatabaseIntegrationTest
{
    private const int QUEUE = 1500;

    private const int WORKERS = 4;

    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario|ManageableStorageScenario $scenario, bool $deletePublished, bool $skipLocked): void
    {
        $scenario->run(static fn(ClockInterface $clock): PdoOutboxStorage => new PdoOutboxStorage(
            pdo: TestDatabase::fresh(),
            deletePublished: $deletePublished,
            skipLocked: $skipLocked,
        ));
    }

    /**
     * @return iterable<string, array{StorageScenario|ManageableStorageScenario, bool, bool}>
     */
    public static function scenarioProvider(): iterable
    {
        foreach ([...StorageContract::scenarios(), ...StorageContract::manageableScenarios()] as $name => $scenario) {
            yield $name . ' (keep as Published)' => [$scenario, false, false];
            yield $name . ' (delete)' => [$scenario, true, false];

            if (TestDatabase::hasSkipLocked()) {
                yield $name . ' (skip locked)' => [$scenario, false, true];
            }
        }
    }

    public function aSchemaQualifiedTableWorks(): void
    {
        $table = match (TestDatabase::name()) {
            'pgsql' => 'public.outbox_qualified',
            'sqlite' => 'main.outbox_qualified',
            default => 'outbox.outbox_qualified',
        };
        $storage = new PdoOutboxStorage(pdo: TestDatabase::fresh($table), table: $table);

        $storage->save($this->message('q-1'));

        Assert::same($storage->getById('q-1')?->getType(), 'order.created');
    }

    public function aRecordedMessageRollsBackWithTheBusinessTransaction(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoOutboxStorage(pdo: $pdo, requireTransaction: true);

        $pdo->beginTransaction();
        $storage->save($this->message('m-1'));
        $storage->saveBatch([$this->message('m-2'), $this->message('m-3')]);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::same($storage->stats()->pending, 0);

        $pdo->beginTransaction();
        $storage->saveBatch([$this->message('m-2'), $this->message('m-3')]);
        $pdo->commit();

        Assert::same($storage->stats()->pending, 2);
    }

    /**
     * The collision is in the third INSERT of the batch; the first two have
     * already been written. Nothing of the batch stays, and the caller gets
     * the core's exception on every database.
     */
    public function aBatchThatCollidesHalfwayLeavesNothingBehind(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('b-1100'));
        $messages = [];

        for ($i = 0; $i < 1200; ++$i) {
            $messages[] = $this->message('b-' . $i);
        }

        $thrown = null;

        try {
            $storage->saveBatch($messages);
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        Assert::instanceOf($thrown?->getPrevious(), \PDOException::class);
        Assert::false($pdo->inTransaction());
        Assert::same($storage->stats()->pending, 1);

        $pdo->exec('DELETE FROM outbox');
        $storage->saveBatch($messages);

        Assert::same($storage->stats()->pending, 1200);
    }

    /**
     * The same collision inside the caller's transaction. The batch is undone
     * through a savepoint: what the caller wrote before it stays, and the
     * transaction goes on — on PostgreSQL, where a failed statement would
     * otherwise abort it, as well.
     */
    public function aBatchThatCollidesInsideATransactionLeavesTheTransactionUsable(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $messages = [];

        for ($i = 0; $i < 1200; ++$i) {
            $messages[] = $this->message('b-' . $i);
        }

        $pdo->beginTransaction();
        $storage->save($this->message('b-1100'));
        $thrown = null;

        try {
            $storage->saveBatch($messages);
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        Assert::notNull($thrown);
        Assert::true($pdo->inTransaction());
        Assert::same($storage->stats()->pending, 1);
        $storage->save($this->message('after'));
        $pdo->commit();

        Assert::same($storage->stats()->pending, 2);
    }

    public function aClaimInsideTheCallersTransactionIsTheCallersToCommit(): void
    {
        $pdo = TestDatabase::fresh();
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: TestDatabase::hasSkipLocked());
        $storage->save($this->message('m-1'));

        $pdo->beginTransaction();
        $claimed = $storage->claimReady($this->now(), [1 => $this->now()], 3);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::count($claimed, 1);
        Assert::same($storage->getById('m-1')?->getStatus(), OutboxStatus::Pending);
    }

    public function aSkipLockedClaimPassesOverRowsAnotherTransactionHolds(): void
    {
        if (!TestDatabase::hasSkipLocked()) {
            Assert::false(TestDatabase::hasSkipLocked());

            return;
        }

        $holder = TestDatabase::fresh();
        $storage = new PdoOutboxStorage(pdo: TestDatabase::connect(), skipLocked: true);
        $storage->saveBatch([$this->message('m-1'), $this->message('m-2'), $this->message('m-3'), $this->message('m-4')]);

        $holder->beginTransaction();
        // one row a statement: on a table this small MySQL answers `IN (...)`
        // with a scan of the whole key and locks every row it reads
        $holder->query("SELECT id FROM outbox WHERE id = 'm-1' FOR UPDATE")->fetchAll();
        $holder->query("SELECT id FROM outbox WHERE id = 'm-3' FOR UPDATE")->fetchAll();

        $started = microtime(as_float: true);
        $claimed = $storage->claimReady($this->now(), [1 => $this->now()], 3);
        $holder->rollBack();

        $ids = array_map(static fn(OutboxMessage $message): string => $message->getId(), $claimed);
        sort($ids);

        Assert::same($ids, ['m-2', 'm-4']);
        Assert::true(microtime(as_float: true) - $started < 5.0);
    }

    #[DataProvider('lockingProvider')]
    public function parallelProcessesShareOneQueueWithoutTakingAMessageTwice(bool $skipLocked): void
    {
        $storage = new PdoOutboxStorage(pdo: TestDatabase::fresh());
        $expected = [];
        $messages = [];

        for ($i = 0; $i < self::QUEUE; ++$i) {
            $expected[] = sprintf('p-%05d', $i);
            $messages[] = $this->message(sprintf('p-%05d', $i));
        }

        $storage->saveBatch($messages);

        [$dsn, $user, $password] = TestDatabase::credentials();
        $startAt = (string) (microtime(as_float: true) + 1.5);
        $processes = [];
        $pipes = [];

        for ($worker = 0; $worker < self::WORKERS; ++$worker) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/claim-worker.php', $dsn, $user ?? '', $password ?? '', $skipLocked ? '1' : '0', '7', $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$worker],
            );
            Assert::true(\is_resource($process));
            $processes[$worker] = $process;
        }

        $taken = [];
        $busyWorkers = 0;

        foreach ($processes as $worker => $process) {
            $output = (string) stream_get_contents($pipes[$worker][1]);
            $errors = (string) stream_get_contents($pipes[$worker][2]);
            Assert::same([proc_close($process), $errors], [0, '']);

            $ids = $output === '' ? [] : explode("\n", trim($output));
            $busyWorkers += $ids === [] ? 0 : 1;
            array_push($taken, ...$ids);
        }

        sort($taken);

        Assert::same($taken, $expected);
        // SQLite hands its one write lock back to the process that never sleeps,
        // so there a single worker may drain the queue while the rest wait
        Assert::true($busyWorkers > 1 || TestDatabase::name() === 'sqlite');
        Assert::same($storage->stats()->published, self::QUEUE);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function lockingProvider(): iterable
    {
        yield 'guarded update' => [false];

        if (TestDatabase::hasSkipLocked()) {
            yield 'skip locked' => [true];
        }
    }

    /**
     * PostgreSQL alone cuts a text at the NUL byte, so there it is refused.
     */
    public function aPayloadWithANulByteIsKeptOrRefusedButNeverCut(): void
    {
        $storage = new PdoOutboxStorage(pdo: TestDatabase::fresh());
        $payload = "a\0b";
        $message = OutboxMessage::create('order.created', $payload, null, $this->now(), 'm-1');

        try {
            $storage->save($message);
            Assert::same($storage->getById('m-1')?->getPayload(), $payload);
            Assert::notSame(TestDatabase::name(), 'pgsql');
        } catch (\InvalidArgumentException) {
            Assert::same(TestDatabase::name(), 'pgsql');
            Assert::null($storage->getById('m-1'));
        }
    }

    private function message(string $id): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: 'order.created',
            payload: '{"id":1}',
            status: OutboxStatus::Pending,
            createdAt: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-02 00:00:00', new \DateTimeZone('UTC'));
    }
}
