<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo;

use Rasuvaeff\Outbox\DuplicateMessageException;
use Rasuvaeff\Outbox\ManageableStorageInterface;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\OutboxStats;
use Rasuvaeff\Outbox\OutboxStatus;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\OutboxPdo\Exception\OutboxWriteOutsideTransactionException;
use Rasuvaeff\OutboxPdo\Internal\Dialect;
use Rasuvaeff\OutboxPdo\Internal\Dialects;
use Rasuvaeff\OutboxPdo\Internal\RowMapper;
use Rasuvaeff\OutboxPdo\Internal\TableName;

/**
 * {@see StorageInterface} and {@see ManageableStorageInterface} over a plain
 * `\PDO`: SQLite, MySQL, MariaDB and PostgreSQL.
 *
 * It takes the application's own connection and never opens another one: a
 * message recorded inside the application's transaction commits or rolls back
 * with the business rows. The storage does not change the connection's
 * attributes either, and requires `PDO::ERRMODE_EXCEPTION` — under any other
 * mode a failed statement would read as "nothing matched".
 *
 * The two kinds of writes the core tells apart are two kinds of statements
 * here. {@see self::save()} and {@see self::saveBatch()} — the application's —
 * insert. Everything a worker writes — {@see self::release()},
 * {@see self::markFailed()}, {@see self::markPublished()},
 * {@see self::markPublishedBatch()} — is an `UPDATE` (or a `DELETE`) with a
 * `WHERE` clause and never creates a row: a message erased or recorded again
 * while it was being delivered does not come back with the worker's outcome.
 *
 * {@see self::claimReady()} writes one random token per call into
 * `claimed_by` and hands it out on every message. `release()` and
 * `markFailed()` put it into their `WHERE`, so a worker whose claim
 * {@see self::releaseStaleClaims()} took away changes nothing and gets
 * `false`. `markPublished()` deliberately ignores it.
 *
 * On MySQL, MariaDB and PostgreSQL a claim without `skipLocked` opens no
 * transaction: it is three statements, each atomic on its own, and the guard
 * in the `UPDATE` decides — a crash between them leaves a claim that
 * {@see self::releaseStaleClaims()} recovers, exactly as a worker killed a
 * moment later would. That keeps a claim free of snapshot conflicts on
 * MariaDB. On SQLite, which locks the whole database, a claim runs in a
 * `BEGIN IMMEDIATE` transaction, so workers wait for each other instead of
 * racing for the same rows.
 *
 * With `skipLocked: true` the claim selects its candidate ids with
 * `FOR UPDATE SKIP LOCKED`, so two workers claiming at once take disjoint rows
 * without one waiting on the other's row locks. The row locks must live until
 * the `UPDATE`, so the claim then runs in a transaction: its own (READ
 * COMMITTED on MySQL and MariaDB) when none is open, otherwise the caller's.
 * MySQL 8+, MariaDB 10.6+ and PostgreSQL 9.5+; SQLite has no such clause and
 * the constructor refuses.
 *
 * With `requireTransaction: true` {@see self::save()} and
 * {@see self::saveBatch()} throw {@see OutboxWriteOutsideTransactionException}
 * unless a transaction is open on the connection — the cheap way to catch a
 * `record()` placed outside the business transaction in development and CI.
 *
 * @api
 */
final readonly class PdoOutboxStorage implements ManageableStorageInterface
{
    /**
     * What {@see self::save()} replaces on a row that already exists: every
     * column but the id.
     */
    private const array REPLACED_COLUMNS = [
        'type',
        'payload',
        'status',
        'created_at',
        'attempts',
        'last_attempt_at',
        'aggregate_id',
        'priority',
        'claimed_by',
        'claimed_at',
    ];

    private const array COLUMNS = ['id', ...self::REPLACED_COLUMNS];

    /**
     * Rows per `INSERT` of {@see self::saveBatch()}: eleven parameters a row,
     * well under the 32,766 SQLite and the 65,535 PostgreSQL accept.
     */
    private const int BATCH_ROWS = 500;

    /**
     * How many times {@see self::claimReady()} chooses candidates before it
     * gives up on a queue where rivals take every one of them first.
     */
    private const int CLAIM_ROUNDS = 100;

    /** The same inside the caller's transaction, where the snapshot may stand still. */
    private const int CLAIM_ROUNDS_IN_A_TRANSACTION = 5;

    private const string BATCH_SAVEPOINT = 'outbox_batch';

    private RowMapper $mapper;

    private Dialect $dialect;

    private string $table;

    private string $columns;

    /**
     * The `SKIP LOCKED` clause of a claim, or null when it was not asked for.
     */
    private ?string $lockClause;

    /**
     * @param \PDO $pdo the connection the application writes its business rows through
     * @param bool $deletePublished delete an acknowledged row instead of keeping
     *                              it as `Published`: the table then holds only
     *                              `Pending`/`Processing`/`Failed` rows and needs
     *                              no `deleteByStatus(Published)` purge, at the
     *                              price of the audit trail of what was sent
     * @param bool $requireTransaction throw {@see OutboxWriteOutsideTransactionException}
     *                                 when a message is recorded with no
     *                                 transaction open
     * @param bool $skipLocked claim with `FOR UPDATE SKIP LOCKED` (not SQLite)
     *
     * @throws \InvalidArgumentException when the table name is not a valid
     *                                   identifier, the driver is not supported,
     *                                   the connection does not throw on errors,
     *                                   or `skipLocked` is asked of SQLite
     */
    public function __construct(
        private \PDO $pdo,
        string $table = 'outbox',
        private bool $deletePublished = false,
        private bool $requireTransaction = false,
        bool $skipLocked = false,
    ) {
        $this->dialect = Dialects::forConnection($pdo);
        $this->table = $this->dialect->quoteTable(new TableName($table));
        $this->columns = implode(', ', array_map($this->dialect->quote(...), self::COLUMNS));
        $this->mapper = new RowMapper();

        if ($pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \InvalidArgumentException('The PDO connection must use PDO::ERRMODE_EXCEPTION');
        }

        $this->lockClause = $skipLocked ? $this->dialect->skipLockedClause() : null;

        if ($skipLocked && $this->lockClause === null) {
            throw new \InvalidArgumentException('The database of this connection has no SKIP LOCKED');
        }
    }

    /**
     * An upsert by id: the row is inserted, or replaced together with whatever
     * claim it carried.
     */
    #[\Override]
    public function save(OutboxMessage $message): void
    {
        if ($this->requireTransaction && !$this->pdo->inTransaction()) {
            throw new OutboxWriteOutsideTransactionException(sprintf(
                'Outbox message "%s" is being recorded outside a transaction; Outbox::record() must run inside the business transaction',
                $message->getId(),
            ));
        }

        $this->run(
            sprintf(
                'INSERT INTO %s (%s) VALUES (%s) %s',
                $this->table,
                $this->columns,
                $this->placeholders(\count(self::COLUMNS)),
                $this->dialect->upsertClause(self::REPLACED_COLUMNS),
            ),
            $this->toValues($message),
        );
    }

    /**
     * Multi-row `INSERT`s of up to 500 rows, all of them in one transaction.
     * The rows are new by contract — this is what `Outbox::recordMany()`
     * writes — so unlike {@see self::save()} it does not upsert, and a
     * duplicate id is the database's error to raise.
     */
    #[\Override]
    public function saveBatch(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        if ($this->requireTransaction && !$this->pdo->inTransaction()) {
            throw new OutboxWriteOutsideTransactionException(sprintf(
                '%d outbox messages are being recorded outside a transaction; Outbox::recordMany() must run inside the business transaction',
                \count($messages),
            ));
        }

        $ids = [];

        // an id twice in the list: refused before anything is sent, with the
        // id named — the database would only say that some row collided
        foreach ($messages as $message) {
            if (isset($ids[$message->getId()])) {
                throw new DuplicateMessageException($message->getId());
            }

            $ids[$message->getId()] = true;
        }

        $row = '(' . $this->placeholders(\count(self::COLUMNS)) . ')';

        $this->allOrNothing(function () use ($messages, $row): void {
            foreach (array_chunk($messages, self::BATCH_ROWS) as $chunk) {
                $values = [];

                foreach ($chunk as $message) {
                    array_push($values, ...$this->toValues($message));
                }

                $this->run(
                    sprintf(
                        'INSERT INTO %s (%s) VALUES %s',
                        $this->table,
                        $this->columns,
                        $row . str_repeat(', ' . $row, \count($chunk) - 1),
                    ),
                    $values,
                );
            }
        });
    }

    /**
     * Runs the inserts of a batch so that a collision leaves none of them
     * behind and reaches the caller as {@see DuplicateMessageException}.
     *
     * Outside a transaction that is a transaction of the storage's own. Inside
     * the caller's it is a savepoint: the rows of the chunks that went in are
     * taken back, and on PostgreSQL — where a failed statement aborts the
     * whole transaction — the caller's transaction stays usable.
     *
     * @param \Closure(): void $inserts
     */
    private function allOrNothing(\Closure $inserts): void
    {
        $nested = $this->pdo->inTransaction();
        $undone = true;

        try {
            if (!$nested) {
                $this->atomically($inserts);

                return;
            }

            $this->pdo->exec('SAVEPOINT ' . self::BATCH_SAVEPOINT);

            try {
                $inserts();
            } catch (\Throwable $failure) {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::BATCH_SAVEPOINT);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . self::BATCH_SAVEPOINT);
                } catch (\PDOException) {
                    // a deadlock on MySQL ends the whole transaction, the
                    // savepoint with it; the caller has to see the deadlock
                    $undone = false;
                }

                throw $failure;
            }

            $this->pdo->exec('RELEASE SAVEPOINT ' . self::BATCH_SAVEPOINT);
        } catch (\PDOException $failure) {
            if ($undone && $this->dialect->isDuplicateKey($failure)) {
                throw new DuplicateMessageException(previous: $failure);
            }

            throw $failure;
        }
    }

    /**
     * The part of the claim's condition that says a message has waited out
     * the delay after its last attempt, built from the map of thresholds: the
     * threshold of the highest key at or below a message's attempt count
     * applies, the lowest key covers every smaller count, and with an empty
     * map nothing is held back.
     *
     * @param array<int, \DateTimeImmutable> $readyThresholds
     *
     * @return array{non-empty-string, list<int|string>} the SQL and its parameters
     */
    private function thresholdCondition(array $readyThresholds): array
    {
        if ($readyThresholds === []) {
            return ['1 = 1', []];
        }

        ksort($readyThresholds);
        $counts = array_keys($readyThresholds);
        $last = \count($counts) - 1;
        $clauses = [];
        $parameters = [];

        foreach ($counts as $index => $count) {
            $bounds = [];

            // the first segment has no lower bound, the last no upper one
            if ($index > 0) {
                $bounds[] = 'attempts >= ?';
                $parameters[] = $count;
            }

            if ($index < $last) {
                $bounds[] = 'attempts < ?';
                $parameters[] = $counts[$index + 1];
            }

            $bounds[] = 'last_attempt_at <= ?';
            $parameters[] = $this->mapper->formatDateTime($readyThresholds[$count]);
            $clauses[] = implode(' AND ', $bounds);
        }

        // AND binds tighter than OR, and the whole is one more operand of the
        // OR it is put into: no parentheses are needed
        return [implode(' OR ', $clauses), $parameters];
    }

    #[\Override]
    public function findPending(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Pending, $types, $limit);
    }

    #[\Override]
    public function findFailed(
        array $types = [],
        int $limit = 1000,
    ): array {
        return $this->findByStatus(OutboxStatus::Failed, $types, $limit);
    }

    /**
     * One `UPDATE ... WHERE id = ? AND status = 'failed'`: the row's current
     * status decides, not the caller's snapshot, so a message a worker or
     * another operator moved meanwhile is left alone.
     */
    #[\Override]
    public function requeue(OutboxMessage $message): bool
    {
        return $this->settle(
            OutboxStatus::Pending,
            0,
            null,
            'id = ? AND status = ?',
            [$message->getId(), OutboxStatus::Failed->value],
        );
    }

    #[\Override]
    public function stats(): OutboxStats
    {
        $counts = [
            OutboxStatus::Pending->value => 0,
            OutboxStatus::Processing->value => 0,
            OutboxStatus::Published->value => 0,
            OutboxStatus::Failed->value => 0,
        ];
        $oldestPending = null;

        $rows = $this->rows(
            sprintf('SELECT status, COUNT(*) AS total, MIN(created_at) AS oldest FROM %s GROUP BY status', $this->table),
            [],
        );

        foreach ($rows as $row) {
            $status = $this->mapper->extractStatus(row: $row);
            $counts[$status->value] = $this->mapper->extractInt(row: $row, column: 'total');

            if ($status === OutboxStatus::Pending) {
                $oldestPending = $this->mapper->extractNullableDateTime(row: $row, column: 'oldest');
            }
        }

        return new OutboxStats(
            pending: $counts[OutboxStatus::Pending->value],
            processing: $counts[OutboxStatus::Processing->value],
            published: $counts[OutboxStatus::Published->value],
            failed: $counts[OutboxStatus::Failed->value],
            oldestPendingCreatedAt: $oldestPending,
        );
    }

    /**
     * Selects the candidate ids, updates them under a `status = 'pending'`
     * guard with a fresh token, and reads back what the token now marks. The
     * `UPDATE` decides who got a row, so two workers never share one. When a
     * rival took every candidate, the selection is repeated, up to 100 times:
     * an empty answer means the queue had nothing ready, not that the race was
     * lost. Inside the caller's transaction it is repeated up to five times,
     * and there an empty answer may mean either.
     */
    #[\Override]
    public function claimReady(
        \DateTimeImmutable $now,
        array $readyThresholds,
        int $maxAttempts,
        array $types = [],
        int $limit = 1000,
    ): array {
        if ($limit < 1) {
            return [];
        }

        [$waitedLongEnough, $thresholdParameters] = $this->thresholdCondition($readyThresholds);

        // `attempts >= ?` is not an optimisation: an exhausted message can
        // only ever be marked Failed, and the caller can only fail what this
        // method returned. Leave it out and nothing terminates it — it stays
        // Pending forever, invisible to an alert watching Failed.
        $select = sprintf(
            'SELECT id FROM %s WHERE status = ? AND (attempts >= ? OR last_attempt_at IS NULL OR %s)%s'
            . ' ORDER BY priority DESC, created_at ASC LIMIT %d',
            $this->table,
            $waitedLongEnough,
            $types === [] ? '' : sprintf(' AND type IN (%s)', $this->placeholders(\count($types))),
            $limit,
        );

        // Rows another worker holds locked are skipped rather than waited
        // for; the `status = 'pending'` guard on the UPDATE below still
        // decides, so the token scheme is unchanged.
        $locking = $select;

        if ($this->lockClause !== null) {
            $locking .= ' ' . $this->lockClause;
        }

        $parameters = [
            OutboxStatus::Pending->value,
            $maxAttempts,
            ...$thresholdParameters,
            ...$types,
        ];
        // the moment the caller's clock shows, not one read here: the
        // thresholds and the age of a claim are measured by one clock
        $claimedAt = $this->mapper->formatDateTime($now);

        $alone = !$this->pdo->inTransaction();

        $claim = function () use ($select, $locking, $parameters, $claimedAt, $alone): array {
            // Candidates chosen a moment ago may all have gone to a rival by
            // the time the UPDATE runs. An empty answer would then say "the
            // queue is empty" while it is not, so the choice is made again.
            // Inside the caller's transaction the snapshot may never change,
            // and repeating is pointless after a few rounds.
            $rounds = $alone ? self::CLAIM_ROUNDS : self::CLAIM_ROUNDS_IN_A_TRANSACTION;

            for ($round = 0; $round < $rounds; ++$round) {
                $ids = $this->ids($locking, $parameters);

                // Nothing unlocked is not nothing ready: to sort, MySQL and
                // MariaDB may lock every row that matches, not only the LIMIT.
                // The UPDATE then waits for that worker. Not inside the
                // caller's transaction: its snapshot would be too old for it.
                if ($ids === [] && $alone && $locking !== $select) {
                    $ids = $this->ids($select, $parameters);
                }

                if ($ids === []) {
                    return [];
                }

                $token = bin2hex(random_bytes(8));
                $claimed = $this->run(
                    sprintf(
                        'UPDATE %s SET status = ?, claimed_by = ?, claimed_at = ? WHERE id IN (%s) AND status = ?',
                        $this->table,
                        $this->placeholders(\count($ids)),
                    ),
                    [
                        OutboxStatus::Processing->value,
                        $token,
                        $claimedAt,
                        ...$ids,
                        OutboxStatus::Pending->value,
                    ],
                );

                if ($claimed > 0) {
                    return $this->claimedBy($token);
                }
            }

            return [];
        };

        $begin = $this->dialect->writeLockBegin();

        if ($begin !== null) {
            return $this->atomically($claim, null, $begin);
        }

        return $this->lockClause === null ? $claim() : $this->atomically($claim, $this->dialect->skipLockedIsolation());
    }

    /**
     * @return list<OutboxMessage> what the token marks, in claim order
     */
    private function claimedBy(string $token): array
    {
        $messages = [];
        $rows = $this->rows(
            sprintf(
                'SELECT %s FROM %s WHERE claimed_by = ? AND status = ? ORDER BY priority DESC, created_at ASC',
                $this->columns,
                $this->table,
            ),
            [$token, OutboxStatus::Processing->value],
        );

        foreach ($rows as $row) {
            $messages[] = $this->mapper->map(row: $row)->withClaimToken($token);
        }

        return $messages;
    }

    /**
     * One `UPDATE ... WHERE id = ? AND status = 'processing' AND claimed_by = ?`.
     * The row decides, not the caller's copy: nothing matches once the claim
     * was released as stale, taken over, or the row was deleted or recorded
     * again.
     */
    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        $token = $message->getClaimToken();
        $condition = 'id = ? AND status = ?';
        $parameters = [$message->getId(), OutboxStatus::Processing->value];

        if ($token !== null) {
            $condition .= ' AND claimed_by = ?';
            $parameters[] = $token;
        }

        return $this->settle(
            OutboxStatus::Pending,
            $message->getAttempts(),
            $this->stamp($message),
            $condition,
            $parameters,
        );
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->markPublishedBatch([$message]);
    }

    /**
     * No `status = 'processing'` guard and no claim token, on purpose. The
     * acknowledgement comes after a successful delivery, so it is right
     * whatever state the row is in and whoever claimed it since — a guard
     * would only leave a row that `releaseStaleClaims()` put back to `Pending`
     * in place, and that is a guaranteed second delivery.
     *
     * An `UPDATE` (or a `DELETE`) by id all the same: a row that is gone is
     * not created.
     */
    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        if ($this->deletePublished) {
            $this->run(
                sprintf('DELETE FROM %s WHERE id IN (%s)', $this->table, $this->placeholders(\count($messages))),
                array_map(static fn(OutboxMessage $message): string => $message->getId(), $messages),
            );

            return;
        }

        // One UPDATE per distinct (attempts, last_attempt_at) pair, so each row
        // ends up with the attempts its own message carries. A batch
        // acknowledged by one consumer shares the attempt stamp, so in practice
        // that is one statement.
        /** @var array<int, array<string, non-empty-list<string>>> $batches attempts → last_attempt_at ('' for none) → ids */
        $batches = [];

        foreach ($messages as $message) {
            $batches[$message->getAttempts()][$this->stamp($message) ?? ''][] = $message->getId();
        }

        foreach ($batches as $attempts => $byStamp) {
            foreach ($byStamp as $stamp => $ids) {
                $this->settle(
                    OutboxStatus::Published,
                    $attempts,
                    $stamp === '' ? null : $stamp,
                    sprintf('id IN (%s)', $this->placeholders(\count($ids))),
                    $ids,
                );
            }
        }
    }

    /**
     * One guarded `UPDATE`, as {@see self::release()}. A copy without a claim
     * token — read with {@see self::getById()} or {@see self::findPending()} —
     * fails a row that is `Pending` or `Processing`; nothing fails a row that
     * is `Published` or already `Failed`.
     */
    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        $token = $message->getClaimToken();

        if ($token === null) {
            $condition = 'id = ? AND status IN (?, ?)';
            $parameters = [$message->getId(), OutboxStatus::Pending->value, OutboxStatus::Processing->value];
        } else {
            $condition = 'id = ? AND status = ? AND claimed_by = ?';
            $parameters = [$message->getId(), OutboxStatus::Processing->value, $token];
        }

        return $this->settle(
            OutboxStatus::Failed,
            $message->getAttempts(),
            $this->stamp($message),
            $condition,
            $parameters,
        );
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        $rows = $this->rows(sprintf('SELECT %s FROM %s WHERE id = ?', $this->columns, $this->table), [$id]);

        return $rows === [] ? null : $this->mapper->map(row: $rows[0]);
    }

    /**
     * Messages still `Processing` whose claim is older than `$claimedBefore` —
     * the ones a worker took and never finished, because it was killed, ran out
     * of memory or hit an exception nothing caught.
     *
     * A `Processing` row with no timestamp counts as stale: it was saved as
     * `Processing` by the application, and {@see self::save()} always clears
     * `claimed_by` and `claimed_at`. No live claim owns it.
     */
    #[\Override]
    public function findStaleClaims(
        \DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): array {
        if ($limit < 1) {
            return [];
        }

        $messages = [];
        $rows = $this->rows(
            sprintf('SELECT %s FROM %s WHERE %s LIMIT %d', $this->columns, $this->table, self::STALE, $limit),
            $this->staleParameters($claimedBefore),
        );

        foreach ($rows as $row) {
            $messages[] = $this->mapper->map(row: $row);
        }

        return $messages;
    }

    /**
     * Puts stale claims back to `Pending` so the next claim picks them up, and
     * returns how many rows were released.
     *
     * Attempts are left untouched: the row does not say whether the worker
     * died before, during or after the delivery. So
     * {@see \Rasuvaeff\Outbox\RetryPolicy} does not cap these returns: a
     * message that kills its worker every time comes back for ever, and holds
     * up the messages claimed with it. Fail it by hand with
     * {@see self::markFailed()}.
     *
     * Run it from a cron or a supervisor hook with a threshold comfortably
     * longer than the slowest batch — releasing a claim a live worker still
     * holds means the message is delivered twice, which the at-least-once
     * contract allows but nobody enjoys. That worker's `release()` and
     * `markFailed()` are refused afterwards; its `markPublished()` still lands.
     */
    #[\Override]
    public function releaseStaleClaims(
        \DateTimeImmutable $claimedBefore,
        int $limit = 1000,
    ): int {
        if ($limit < 1) {
            return 0;
        }

        $stale = $this->staleParameters($claimedBefore);
        $ids = $this->ids(sprintf('SELECT id FROM %s WHERE %s LIMIT %d', $this->table, self::STALE, $limit), $stale);

        if ($ids === []) {
            return 0;
        }

        // The staleness predicate is repeated here on purpose. Selecting the
        // ids and updating them are two statements, and between them a
        // concurrent recovery can release a row and a worker can claim it
        // again with a fresh timestamp. Updating on the id list alone would
        // then reset that live claim to Pending and hand the message to a
        // second worker while the first is still delivering it.
        return $this->run(
            sprintf(
                'UPDATE %s SET status = ?, claimed_by = NULL, claimed_at = NULL WHERE id IN (%s) AND %s',
                $this->table,
                $this->placeholders(\count($ids)),
                self::STALE_UNORDERED,
            ),
            [OutboxStatus::Pending->value, ...$ids, ...$stale],
        );
    }

    /**
     * Deletes every row in the given status — or, with $olderThan, only those
     * created before that moment, so a `Published` purge can keep the recent
     * rows an audit or a deduplication check may still want to see.
     */
    #[\Override]
    public function deleteByStatus(OutboxStatus $status, ?\DateTimeImmutable $olderThan = null): int
    {
        if (!$olderThan instanceof \DateTimeImmutable) {
            return $this->run(sprintf('DELETE FROM %s WHERE status = ?', $this->table), [$status->value]);
        }

        return $this->run(
            sprintf('DELETE FROM %s WHERE status = ? AND created_at < ?', $this->table),
            [$status->value, $this->mapper->formatDateTime($olderThan)],
        );
    }

    /**
     * One `DELETE ... WHERE aggregate_id IN (...)`, whatever the status. Run
     * it inside the transaction that erases the subject: a message a worker is
     * delivering at that moment may still reach its consumer, but the worker's
     * outcome cannot bring the row back.
     */
    #[\Override]
    public function deleteByAggregate(array $aggregateIds, array $types = []): int
    {
        if ($aggregateIds === []) {
            return 0;
        }

        return $this->run(
            sprintf(
                'DELETE FROM %s WHERE aggregate_id IN (%s)%s',
                $this->table,
                $this->placeholders(\count($aggregateIds)),
                $types === [] ? '' : sprintf(' AND type IN (%s)', $this->placeholders(\count($types))),
            ),
            [...$aggregateIds, ...$types],
        );
    }

    private const string STALE_UNORDERED = 'status = ? AND (claimed_at IS NULL OR claimed_at < ?)';

    private const string STALE = self::STALE_UNORDERED . ' ORDER BY priority DESC, created_at ASC';

    /**
     * @return array{string, string}
     */
    private function staleParameters(\DateTimeImmutable $claimedBefore): array
    {
        return [OutboxStatus::Processing->value, $this->mapper->formatDateTime($claimedBefore)];
    }

    /**
     * An outcome as one guarded `UPDATE`: the new status, the attempt stamp,
     * and no claim. False when no row matched.
     *
     * @param list<int|string|null> $parameters
     */
    private function settle(OutboxStatus $status, int $attempts, ?string $lastAttemptAt, string $condition, array $parameters): bool
    {
        $updated = $this->run(
            sprintf(
                'UPDATE %s SET status = ?, attempts = ?, last_attempt_at = ?, claimed_by = NULL, claimed_at = NULL WHERE %s',
                $this->table,
                $condition,
            ),
            [$status->value, $attempts, $lastAttemptAt, ...$parameters],
        );

        return $updated > 0;
    }

    /**
     * @param list<string> $types
     *
     * @return list<OutboxMessage>
     */
    private function findByStatus(OutboxStatus $status, array $types, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $messages = [];
        $rows = $this->rows(
            sprintf(
                'SELECT %s FROM %s WHERE status = ?%s ORDER BY priority DESC, created_at ASC LIMIT %d',
                $this->columns,
                $this->table,
                $types === [] ? '' : sprintf(' AND type IN (%s)', $this->placeholders(\count($types))),
                $limit,
            ),
            [$status->value, ...$types],
        );

        foreach ($rows as $row) {
            $messages[] = $this->mapper->map(row: $row);
        }

        return $messages;
    }

    /**
     * Runs the steps in the caller's transaction when one is open, otherwise
     * in a transaction of its own.
     *
     * @template T
     *
     * @param \Closure(): T $steps
     * @param ?string $isolation a statement to run before an own transaction begins
     * @param ?string $begin the statement that begins an own transaction, when
     *                       it is not a plain `BEGIN`
     *
     * @return T
     */
    private function atomically(\Closure $steps, ?string $isolation = null, ?string $begin = null): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $steps();
        }

        if ($isolation !== null) {
            $this->pdo->exec($isolation);
        }

        // A transaction begun by a statement is ended by one: before PHP 8.4
        // PDO does not see such a transaction on SQLite and refuses to
        // commit it.
        if ($begin === null) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec($begin);
        }

        try {
            $result = $steps();

            if ($begin === null) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('COMMIT');
            }
        } catch (\Throwable $e) {
            // a refused COMMIT leaves the transaction open on SQLite: every
            // later write would join it and be lost with the connection
            try {
                if ($begin === null) {
                    $this->pdo->rollBack();
                } else {
                    $this->pdo->exec('ROLLBACK');
                }
            } catch (\PDOException) {
                // the database has already ended the transaction itself; what
                // the caller has to see is why
            }

            throw $e;
        }

        return $result;
    }

    /**
     * Prepares and executes a statement, and lets nothing pass that the
     * database would write differently or not at all.
     *
     * @param list<int|string|null> $parameters
     *
     * @throws \InvalidArgumentException when a value has a NUL byte and the database cannot hold it
     *
     * @return \PDOStatement<mixed>
     */
    private function execute(string $sql, array $parameters): \PDOStatement
    {
        if (!$this->dialect->holdsNul()) {
            foreach ($parameters as $parameter) {
                if (\is_string($parameter) && str_contains($parameter, "\0")) {
                    throw new \InvalidArgumentException('PostgreSQL cannot hold a NUL byte in a text value');
                }
            }
        }

        $statement = $this->pdo->prepare($sql);

        // with emulated prepares pdo_pgsql answers a string that is not valid
        // UTF-8 with false, and throws nothing under ERRMODE_EXCEPTION either
        if (!$statement->execute($parameters)) {
            throw new \PDOException('The driver did not execute the statement');
        }

        return $statement;
    }

    /**
     * Executes a statement and returns the number of rows it affected.
     *
     * @param list<int|string|null> $parameters
     *
     * @return int<0, max>
     */
    private function run(string $sql, array $parameters): int
    {
        $statement = $this->execute($sql, $parameters);

        return max(0, $statement->rowCount());
    }

    /**
     * @param list<int|string|null> $parameters
     *
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $sql, array $parameters): array
    {
        $rows = [];

        /** @var mixed $row */
        foreach ($this->fetch($sql, $parameters, \PDO::FETCH_ASSOC) as $row) {
            if (\is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<int|string|null> $parameters
     *
     * @return list<string>
     */
    private function ids(string $sql, array $parameters): array
    {
        $ids = [];

        /** @var mixed $id */
        foreach ($this->fetch($sql, $parameters, \PDO::FETCH_COLUMN) as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param list<int|string|null> $parameters
     *
     * @return array<array-key, mixed>
     */
    private function fetch(string $sql, array $parameters, int $mode): array
    {
        $statement = $this->execute($sql, $parameters);

        return $statement->fetchAll($mode);
    }

    /**
     * @param positive-int $count
     */
    private function placeholders(int $count): string
    {
        return '?' . str_repeat(', ?', $count - 1);
    }

    private function stamp(OutboxMessage $message): ?string
    {
        $lastAttemptAt = $message->getLastAttemptAt();

        return $lastAttemptAt instanceof \DateTimeImmutable ? $this->mapper->formatDateTime($lastAttemptAt) : null;
    }

    /**
     * The values of {@see self::COLUMNS}, in that order. A recorded row never
     * carries a claim.
     *
     * @return list<int|string|null>
     */
    private function toValues(OutboxMessage $message): array
    {
        return [
            $message->getId(),
            $message->getType(),
            $message->getPayload(),
            $message->getStatus()->value,
            $this->mapper->formatDateTime($message->getCreatedAt()),
            $message->getAttempts(),
            $this->stamp($message),
            $message->getAggregateId(),
            $message->getPriority(),
            null,
            null,
        ];
    }
}
