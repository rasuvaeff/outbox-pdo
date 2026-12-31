<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests;

use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\OutboxPdo\Exception\OutboxWriteOutsideTransactionException;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxPdo\Tests\Support\SilentStatement;
use Rasuvaeff\OutboxPdo\Tests\Support\SpyPdo;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

/**
 * What the contract scenarios do not see: the constructor's refusals, the
 * transaction a message is recorded in, the statements a call costs, and a
 * rival taking the rows a claim has just chosen.
 */
#[Test]
#[Covers(PdoOutboxStorage::class)]
#[Covers(OutboxWriteOutsideTransactionException::class)]
final class PdoOutboxStorageTest
{
    public function refusesAConnectionThatDoesNotThrow(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);

        Expect::exception(\InvalidArgumentException::class)->withMessage('The PDO connection must use PDO::ERRMODE_EXCEPTION');

        new PdoOutboxStorage($pdo);
    }

    public function refusesAConnectionThatOnlyWarns(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_WARNING);

        Expect::exception(\InvalidArgumentException::class);

        new PdoOutboxStorage($pdo);
    }

    public function refusesSkipLockedOnSqlite(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('The database of this connection has no SKIP LOCKED');

        new PdoOutboxStorage(pdo: new \PDO('sqlite::memory:'), skipLocked: true);
    }

    public function refusesAnInvalidTableName(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Invalid table name "outbox; DROP TABLE users"');

        new PdoOutboxStorage(pdo: new \PDO('sqlite::memory:'), table: 'outbox; DROP TABLE users');
    }

    public function worksOnATableOfAnotherName(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        OutboxSchema::create($pdo, 'main.jobs');
        $storage = new PdoOutboxStorage(pdo: $pdo, table: 'main.jobs');

        $storage->save($this->message('m-1'));

        Assert::same($storage->getById('m-1')?->getPayload(), '{"id":1}');
        Assert::same($pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn(), 1);
    }

    public function saveOutsideATransactionIsRefusedWhenOneIsRequired(): void
    {
        $storage = new PdoOutboxStorage(pdo: $this->database(), requireTransaction: true);

        Expect::exception(OutboxWriteOutsideTransactionException::class)->withMessage(
            'Outbox message "m-1" is being recorded outside a transaction; Outbox::record() must run inside the business transaction',
        );

        $storage->save($this->message('m-1'));
    }

    public function saveBatchOutsideATransactionIsRefusedWhenOneIsRequired(): void
    {
        $storage = new PdoOutboxStorage(pdo: $this->database(), requireTransaction: true);

        Expect::exception(OutboxWriteOutsideTransactionException::class)->withMessage(
            '2 outbox messages are being recorded outside a transaction; Outbox::recordMany() must run inside the business transaction',
        );

        $storage->saveBatch([$this->message('m-1'), $this->message('m-2')]);
    }

    public function aRequiredTransactionLetsWritesThroughAndCommitsWithTheCaller(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo, requireTransaction: true);

        $pdo->beginTransaction();
        $storage->save($this->message('m-1'));
        $storage->saveBatch([$this->message('m-2'), $this->message('m-3')]);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::same($storage->stats()->pending, 0);
    }

    public function anEmptyBatchIsNotAWriteEvenWhenATransactionIsRequired(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo, requireTransaction: true);

        $storage->saveBatch([]);

        Assert::same($pdo->prepared, []);
        Assert::false($pdo->inTransaction());
    }

    public function withoutTheRequirementWritesNeedNoTransaction(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $storage->save($this->message('m-1'));
        $storage->saveBatch([$this->message('m-2')]);

        Assert::same($storage->stats()->pending, 2);
        Assert::false($pdo->inTransaction());
    }

    public function aBatchIsWrittenFiveHundredRowsAStatement(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $storage->saveBatch($this->messages(500));
        Assert::count($pdo->preparedWith('INSERT'), 1);

        $pdo->exec('DELETE FROM outbox');
        $pdo->prepared = [];
        $storage->saveBatch($this->messages(1001));

        Assert::count($pdo->preparedWith('INSERT'), 3);
        Assert::same(substr_count($pdo->preparedWith('INSERT')[0], '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'), 500);
        Assert::same(substr_count($pdo->preparedWith('INSERT')[2], '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'), 1);
        Assert::same($storage->stats()->pending, 1001);
    }

    /**
     * A collision in the second INSERT of a batch takes the rows of the first
     * one back, and reaches the caller as the core's exception, not the
     * driver's.
     */
    public function aBatchThatCollidesHalfwayLeavesNothingBehind(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-00599'));
        $thrown = null;

        try {
            $storage->saveBatch($this->messages(600));
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        // the database says that some row collided, not which one
        Assert::null($thrown?->messageId);
        Assert::instanceOf($thrown?->getPrevious(), \PDOException::class);
        Assert::false($pdo->inTransaction());
        Assert::same($storage->stats()->pending, 1);
    }

    /**
     * Inside the caller's transaction the batch is undone through a savepoint:
     * the rows of its first INSERT are gone, what the caller wrote before
     * stays, and the transaction can go on.
     */
    public function aBatchThatCollidesInsideTheCallersTransactionIsUndoneAlone(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $pdo->beginTransaction();
        $storage->save($this->message('m-00599'));
        $thrown = null;

        try {
            $storage->saveBatch($this->messages(600));
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        Assert::notNull($thrown);
        Assert::true($pdo->inTransaction());
        Assert::same($storage->stats()->pending, 1);
        $storage->save($this->message('after'));
        $pdo->commit();

        Assert::same($storage->stats()->pending, 2);
        Assert::same($this->savepoints($pdo), ['SAVEPOINT outbox_batch', 'ROLLBACK TO SAVEPOINT outbox_batch', 'RELEASE SAVEPOINT outbox_batch']);
    }

    public function aBatchInsideTheCallersTransactionReleasesItsSavepoint(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $pdo->beginTransaction();
        $storage->saveBatch($this->messages(2));
        $pdo->commit();

        Assert::same($this->savepoints($pdo), ['SAVEPOINT outbox_batch', 'RELEASE SAVEPOINT outbox_batch']);
        Assert::same($storage->stats()->pending, 2);
    }

    /**
     * An id twice in the list never reaches the database: the storage can
     * name it, and on PostgreSQL the caller's transaction is not aborted.
     */
    public function anIdTwiceInTheListIsRefusedBeforeAnythingIsSent(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $pdo->prepared = [];
        $thrown = null;

        try {
            $storage->saveBatch([$this->message('m-1'), $this->message('m-2'), $this->message('m-1')]);
        } catch (DuplicateMessageException $e) {
            $thrown = $e;
        }

        Assert::same($thrown?->messageId, 'm-1');
        Assert::same($pdo->prepared, []);
    }

    /**
     * Only a collision on the id becomes a DuplicateMessageException: any
     * other failure of the INSERT is the driver's, unchanged.
     */
    public function anotherFailureOfABatchIsNotADuplicate(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $pdo->exec('DROP TABLE outbox');
        $thrown = null;

        try {
            $storage->saveBatch($this->messages(2));
        } catch (\PDOException $e) {
            $thrown = $e;
        }

        Assert::notNull($thrown);
        Assert::false($pdo->inTransaction());
    }

    public function aNonPositiveLimitAsksForNothing(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $storage->save($this->message('m-2')->withStatus(OutboxStatus::Failed));
        $storage->save($this->message('m-3')->withStatus(OutboxStatus::Processing));
        $pdo->prepared = [];

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3, [], 0), []);
        Assert::same($storage->findPending([], 0), []);
        Assert::same($storage->findFailed([], 0), []);
        Assert::same($storage->findStaleClaims($this->now(), 0), []);
        Assert::same($storage->releaseStaleClaims($this->now(), 0), 0);
        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3, [], -1), []);
        Assert::same($pdo->prepared, []);

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3, [], 1), 1);
        Assert::count($storage->findPending([], 1), 0);
        Assert::count($storage->findFailed([], 1), 1);
        Assert::count($storage->findStaleClaims($this->now(), 1), 1);
        Assert::same($storage->releaseStaleClaims($this->now(), 1), 1);
    }

    public function emptyListsCostNoStatement(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $storage->markPublishedBatch([]);
        Assert::same($storage->deleteByAggregate([]), 0);
        Assert::same($storage->deleteByAggregate([], ['order.created']), 0);

        Assert::same($pdo->prepared, []);
    }

    /**
     * The storage has no clock: the claim is stamped with the moment the
     * caller passed, so the thresholds and the age of a claim share a clock.
     */
    public function theClaimIsStampedWithTheMomentTheCallerPassed(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));

        $storage->claimReady(new \DateTimeImmutable('2020-02-03 04:05:06', new \DateTimeZone('UTC')), [], 3);

        Assert::same($pdo->query('SELECT claimed_at FROM outbox')->fetchColumn(), '2020-02-03 04:05:06');
    }

    public function aClaimOnSqliteRunsInItsOwnImmediateTransaction(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $pdo->executed = [];

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'COMMIT']);
        Assert::false($pdo->inTransaction());

        // an empty queue ends the transaction as well
        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3), []);
        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'COMMIT', 'BEGIN IMMEDIATE', 'COMMIT']);
    }

    public function aClaimInsideTheCallersTransactionIsTheCallersToCommit(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));

        $pdo->beginTransaction();
        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();

        Assert::same($storage->getById('m-1')?->getStatus(), OutboxStatus::Pending);
    }

    public function aClaimThatFailsRollsItsTransactionBackAndRethrows(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $pdo->executed = [];
        $pdo->before = static function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE')) {
                throw new \RuntimeException('The connection is gone');
            }
        };

        try {
            $storage->claimReady($this->now(), [1 => $this->now()], 3);
            Assert::fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'The connection is gone');
        }

        Assert::same($pdo->executed, ['BEGIN IMMEDIATE', 'ROLLBACK']);
        $pdo->before = null;
        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
    }

    public function aClaimWaitsForAnotherWriterInsteadOfReadingAroundIt(): void
    {
        $file = sys_get_temp_dir() . '/outbox-pdo-unit-' . getmypid() . '.sqlite';
        @unlink($file);
        $holder = new \PDO('sqlite:' . $file);
        OutboxSchema::create($holder);
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_TIMEOUT => 1]);
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));

        $holder->exec('BEGIN IMMEDIATE');

        try {
            $storage->claimReady($this->now(), [1 => $this->now()], 3);
            Assert::fail('The claim must wait for the write lock and time out');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('locked');
        } finally {
            $holder->exec('ROLLBACK');
        }

        Assert::false($pdo->inTransaction());
        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
        unlink($file);
    }

    public function aClaimChoosesAgainWhenARivalTookEveryCandidate(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->saveBatch($this->messages(10));
        $this->letARivalTakeTheHead($pdo, times: 4);

        $claimed = $storage->claimReady($this->now(), [1 => $this->now()], 3, [], 1);

        Assert::same(array_map(static fn(OutboxMessage $message): string => $message->getId(), $claimed), ['m-00004']);
        Assert::count($pdo->preparedWith('SELECT id'), 5);
        Assert::false($pdo->inTransaction());
    }

    public function aClaimOutlastsManyRivalsButNotForEver(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->saveBatch($this->messages(300));
        $this->letARivalTakeTheHead($pdo, times: 99);

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3, [], 1), 1);

        $this->letARivalTakeTheHead($pdo, times: 200);
        $pdo->prepared = [];

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3, [], 1), []);
        Assert::count($pdo->preparedWith('SELECT id'), 100);
        Assert::false($pdo->inTransaction());
    }

    /**
     * Under REPEATABLE READ the snapshot of the caller's transaction shows the
     * same rows in every round.
     */
    public function insideTheCallersTransactionAClaimGivesUpAfterFiveLostRounds(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->saveBatch($this->messages(10));
        $this->letARivalTakeTheHead($pdo, times: 5);
        $pdo->beginTransaction();

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3, [], 1), []);
        Assert::count($pdo->preparedWith('SELECT id'), 5);
        Assert::same($storage->stats()->pending, 5);
        $pdo->rollBack();
    }

    /**
     * MySQL and MariaDB may lock more rows than the LIMIT to sort them, so a
     * rival can hold every ready row while most of them stay free.
     */
    public function aSkipLockedClaimThatSkippedEverythingLooksAgainWithoutTheLock(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: true);
        $storage->saveBatch([$this->message('m-1')]);
        $pdo->prepared = [];
        $pdo->skipsEverything = true;

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
        Assert::count($pdo->preparedWith('SELECT id'), 2);
        Assert::string($pdo->prepared[0])->contains('SKIP LOCKED');
        Assert::string($pdo->prepared[1])->notContains('SKIP LOCKED');
    }

    public function insideTheCallersTransactionASkipLockedClaimAsksOnce(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: true);
        $storage->saveBatch([$this->message('m-1')]);
        $pdo->prepared = [];
        $pdo->skipsEverything = true;
        $pdo->beginTransaction();

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3), []);
        Assert::count($pdo->preparedWith('SELECT id'), 1);
        $pdo->rollBack();
    }

    /**
     * SQLite refuses a COMMIT while another connection reads and leaves the
     * transaction open. Everything the process wrote afterwards was lost.
     */
    public function aRefusedCommitLeavesNoTransactionOpen(): void
    {
        $file = sys_get_temp_dir() . '/outbox-pdo-commit-' . getmypid() . '.sqlite';
        @unlink($file);
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_TIMEOUT => 0]);
        OutboxSchema::create($pdo);
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $reader = new \PDO('sqlite:' . $file);
        $open = $reader->query('SELECT id FROM outbox');
        $open->fetch();

        foreach ([
            static fn(): array => $storage->claimReady(new \DateTimeImmutable('2026-01-02'), [], 3),
            fn(): mixed => $storage->saveBatch([$this->message('b-1'), $this->message('b-2')]),
        ] as $write) {
            try {
                $write();
                Assert::fail('The commit must be refused');
            } catch (\PDOException $e) {
                Assert::string($e->getMessage())->contains('locked');
            }
        }

        $open->closeCursor();
        $storage->save($this->message('m-2'));
        $storage->saveBatch([$this->message('b-1'), $this->message('b-2')]);

        Assert::same((int) $reader->query('SELECT COUNT(*) FROM outbox')->fetchColumn(), 4);
        unlink($file);
    }

    public function aFailedRollbackDoesNotReplaceTheFailure(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $pdo->before = static function (): void {
            throw new \PDOException('database or disk is full');
        };
        $pdo->beforeExec = static function (string $sql): void {
            if ($sql === 'ROLLBACK') {
                throw new \PDOException('cannot rollback - no transaction is active');
            }
        };

        Expect::exception(\PDOException::class)->withMessage('database or disk is full');

        $storage->claimReady($this->now(), [], 3);
    }

    /**
     * A deadlock on MySQL ends the transaction and the savepoint with it. A
     * retry looks at the code of the deadlock, not of the lost savepoint.
     */
    public function aLostSavepointDoesNotReplaceTheFailure(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $pdo->before = static function (): void {
            throw new \PDOException('Deadlock found when trying to get lock');
        };
        $pdo->beforeExec = $this->withoutASavepoint();
        $pdo->beginTransaction();

        Expect::exception(\PDOException::class)->withMessage('Deadlock found when trying to get lock');

        $storage->saveBatch($this->messages(2));
    }

    /**
     * DuplicateMessageException promises that nothing of the batch is left.
     */
    public function aCollisionThatCouldNotBeUndoneIsNotReportedAsADuplicate(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-00001'));
        $pdo->beforeExec = $this->withoutASavepoint();
        $pdo->beginTransaction();

        try {
            $storage->saveBatch($this->messages(2));
            Assert::fail('The collision must be reported');
        } catch (\PDOException $e) {
            Assert::string($e->getMessage())->contains('UNIQUE constraint failed');
        }
    }

    public function postgresqlRefusesANulByteInEveryValue(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $calls = [
            fn(): mixed => $storage->save($this->message("m\0-2")),
            fn(): mixed => $storage->saveBatch([$this->message('m-3'), $this->message("m\0-4")]),
            static fn(): mixed => $storage->getById("m-1\0"),
            static fn(): mixed => $storage->deleteByAggregate(["user\0:1"]),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                Assert::fail('The value would be cut at the NUL byte');
            } catch (\InvalidArgumentException $e) {
                Assert::same($e->getMessage(), 'PostgreSQL cannot hold a NUL byte in a text value');
            }
        }

        Assert::same($storage->stats()->pending, 1);
        Assert::false($pdo->inTransaction());
    }

    public function otherDatabasesKeepANulByte(): void
    {
        foreach (['sqlite', 'mysql'] as $driver) {
            $storage = new PdoOutboxStorage(pdo: $this->database($driver));
            $storage->saveBatch([$this->message("m\0-1")]);

            Assert::same($storage->getById("m\0-1")?->getId(), "m\0-1");
        }
    }

    public function aStatementTheDriverSilentlyRefusedIsAnError(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [SilentStatement::class]);

        foreach ([fn(): mixed => $storage->save($this->message('m-1')), static fn(): mixed => $storage->getById('m-1')] as $call) {
            try {
                $call();
                Assert::fail('Nothing was executed');
            } catch (\PDOException $e) {
                Assert::same($e->getMessage(), 'The driver did not execute the statement');
            }
        }
    }

    public function aClaimKeepsWhatItWonWhenARivalTookOnlyAPart(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->saveBatch($this->messages(10));
        $this->letARivalTakeTheHead($pdo, times: 1);

        $claimed = $storage->claimReady($this->now(), [1 => $this->now()], 3, [], 3);

        Assert::same(array_map(static fn(OutboxMessage $message): string => $message->getId(), $claimed), ['m-00001', 'm-00002']);
        Assert::count($pdo->preparedWith('SELECT id'), 1);
    }

    public function staleRecoveryOpensNoTransaction(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1')->withStatus(OutboxStatus::Processing));
        $inside = [];
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$inside): void {
            $inside[] = $pdo->inTransaction();
        };

        Assert::same($storage->releaseStaleClaims($this->now()), 1);
        Assert::same($inside, [false, false]);
    }

    public function aSkipLockedClaimLocksItsCandidatesInsideATransaction(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: true);
        $storage->save($this->message('m-1'));
        $pdo->prepared = [];
        $pdo->executed = [];
        $inside = [];
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$inside): void {
            $inside[] = $pdo->inTransaction();
        };

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3, ['order.created'], 5), 1);
        Assert::same($inside, [true, true, true]);
        Assert::false($pdo->inTransaction());
        Assert::same($pdo->executed, []);
        Assert::same(
            $pdo->prepared[0],
            'SELECT id FROM "outbox" WHERE status = ? AND (attempts >= ? OR last_attempt_at IS NULL OR last_attempt_at <= ?)'
            . ' AND type IN (?) ORDER BY priority DESC, created_at ASC LIMIT 5 FOR UPDATE SKIP LOCKED',
        );
    }

    public function aSkipLockedClaimOnMysqlSetsTheIsolationLevelFirst(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: true);
        $pdo->executed = [];
        $began = null;
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$began): void {
            $began ??= [$pdo->executed, $pdo->inTransaction()];
        };

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3), []);
        Assert::same($began, [['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], true]);
        Assert::false($pdo->inTransaction());
        Assert::string($pdo->prepared[0])->contains('FROM `outbox`');
    }

    public function aSkipLockedClaimInsideTheCallersTransactionSetsNothing(): void
    {
        $pdo = $this->database('mysql');
        $storage = new PdoOutboxStorage(pdo: $pdo, skipLocked: true);
        $pdo->beginTransaction();
        $pdo->executed = [];

        Assert::same($storage->claimReady($this->now(), [1 => $this->now()], 3), []);
        Assert::same($pdo->executed, []);
        Assert::true($pdo->inTransaction());
        $pdo->rollBack();
    }

    public function aPlainClaimOnAServerDatabaseOpensNoTransaction(): void
    {
        $pdo = $this->database('pgsql');
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $pdo->prepared = [];
        $pdo->executed = [];
        $inside = [];
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$inside): void {
            $inside[] = $pdo->inTransaction();
        };

        Assert::count($storage->claimReady($this->now(), [1 => $this->now()], 3), 1);
        Assert::same($inside, [false, false, false]);
        Assert::same($pdo->executed, []);
        Assert::same(
            $pdo->prepared[0],
            'SELECT id FROM "outbox" WHERE status = ? AND (attempts >= ? OR last_attempt_at IS NULL OR last_attempt_at <= ?)'
            . ' ORDER BY priority DESC, created_at ASC LIMIT 1000',
        );
    }

    public function saveReplacesEveryColumnButTheId(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        $storage->save($this->message('m-1'));

        Assert::same(
            $pdo->prepared,
            [
                'INSERT INTO "outbox" ("id", "type", "payload", "status", "created_at", "attempts", "last_attempt_at",'
                . ' "aggregate_id", "priority", "claimed_by", "claimed_at") VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON CONFLICT ("id") DO UPDATE SET "type" = excluded."type", "payload" = excluded."payload",'
                . ' "status" = excluded."status", "created_at" = excluded."created_at", "attempts" = excluded."attempts",'
                . ' "last_attempt_at" = excluded."last_attempt_at", "aggregate_id" = excluded."aggregate_id",'
                . ' "priority" = excluded."priority", "claimed_by" = excluded."claimed_by", "claimed_at" = excluded."claimed_at"',
            ],
        );
    }

    public function aClaimTokenIsSixteenHexCharacters(): void
    {
        $storage = new PdoOutboxStorage(pdo: $this->database());
        $storage->save($this->message('m-1'));

        $token = $storage->claimReady($this->now(), [1 => $this->now()], 3)[0]->getClaimToken();

        Assert::same(preg_match('/^[0-9a-f]{16}\z/', (string) $token), 1);
    }

    public function acknowledgingByDeletionIsOneStatement(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo, deletePublished: true);
        $storage->saveBatch($this->messages(3));
        $pdo->prepared = [];

        $storage->markPublishedBatch($this->messages(3));

        Assert::same($pdo->prepared, ['DELETE FROM "outbox" WHERE id IN (?, ?, ?)']);
        Assert::same($storage->stats()->pending, 0);
    }

    public function staleRecoveryWithNothingStaleStopsAfterTheSelect(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);
        $storage->save($this->message('m-1'));
        $pdo->prepared = [];

        Assert::same($storage->releaseStaleClaims($this->now()), 0);
        Assert::count($pdo->prepared, 1);
    }

    public function staleRecoveryReleasesEveryStaleClaimItSelected(): void
    {
        $pdo = $this->database();
        $storage = new PdoOutboxStorage(pdo: $pdo);

        foreach (['m-1', 'm-2', 'm-3'] as $id) {
            $storage->save($this->message($id)->withStatus(OutboxStatus::Processing));
        }

        Assert::same($storage->releaseStaleClaims($this->now(), 2), 2);
        Assert::same($storage->releaseStaleClaims($this->now()), 1);
        Assert::same($storage->stats()->pending, 3);
    }

    /**
     * Before each of the next `$times` claiming `UPDATE`s, a rival claims the
     * message at the head of the queue.
     */
    private function letARivalTakeTheHead(SpyPdo $pdo, int $times): void
    {
        $pdo->before = static function (string $sql, SpyPdo $pdo) use (&$times): void {
            if ($times < 1 || !str_contains($sql, 'claimed_by = ?, claimed_at = ?')) {
                return;
            }

            --$times;
            $pdo->exec(
                "UPDATE outbox SET status = 'processing', claimed_by = 'rival', claimed_at = '2026-01-02 00:00:00'"
                . " WHERE id = (SELECT id FROM outbox WHERE status = 'pending' ORDER BY created_at ASC LIMIT 1)",
            );
        };
    }

    /**
     * An empty outbox on SQLite, behind a connection that names the given driver.
     */
    private function database(string $driver = 'sqlite'): SpyPdo
    {
        $pdo = new SpyPdo($driver);

        foreach (OutboxSchema::forDriver('sqlite') as $statement) {
            $pdo->exec($statement);
        }

        return $pdo;
    }

    /**
     * @return list<OutboxMessage> `m-00000`, `m-00001`, … each a second younger than the one before
     */
    private function messages(int $count): array
    {
        $messages = [];

        for ($i = 0; $i < $count; ++$i) {
            $messages[] = $this->message(sprintf('m-%05d', $i), $i);
        }

        return $messages;
    }

    private function message(string $id, int $secondsLater = 0): OutboxMessage
    {
        return new OutboxMessage(
            id: $id,
            type: 'order.created',
            payload: '{"id":1}',
            status: OutboxStatus::Pending,
            createdAt: (new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $secondsLater)),
        );
    }

    /**
     * @return \Closure(string): void
     */
    private function withoutASavepoint(): \Closure
    {
        return static function (string $sql): void {
            if (str_starts_with($sql, 'ROLLBACK TO')) {
                throw new \PDOException('SAVEPOINT outbox_batch does not exist');
            }
        };
    }

    /**
     * @return list<string> the savepoint statements the connection executed
     */
    private function savepoints(SpyPdo $pdo): array
    {
        return array_values(array_filter($pdo->executed, static fn(string $sql): bool => str_contains($sql, 'SAVEPOINT')));
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-03 00:00:00', new \DateTimeZone('UTC'));
    }
}
