<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Internal;

/**
 * Where the supported databases disagree: quoting, the upsert, row locking,
 * the isolation level of a claim, and the DDL.
 *
 * @internal
 */
interface Dialect
{
    public function quote(string $identifier): string;

    public function quoteTable(TableName $table): string;

    /**
     * What follows `INSERT ... VALUES (...)` to make it replace the row with
     * the same id.
     *
     * @param non-empty-list<string> $columns every inserted column but `id`
     */
    public function upsertClause(array $columns): string;

    /**
     * The clause that makes a `SELECT` lock its rows and skip the ones another
     * transaction holds, or null when the database has none.
     */
    public function skipLockedClause(): ?string;

    /**
     * A statement to run before `BEGIN` of the transaction a `SKIP LOCKED`
     * claim runs in, or null when the default isolation level does.
     */
    public function skipLockedIsolation(): ?string;

    /**
     * The statement that opens a transaction holding the write lock from its
     * first moment, for a database that locks as a whole; null where rows are
     * locked one by one and a claim needs no transaction.
     */
    public function writeLockBegin(): ?string;

    /**
     * Whether the failure says "a row with this primary key is already there"
     * and nothing else.
     */
    public function isDuplicateKey(\PDOException $failure): bool;

    /**
     * Whether a text value keeps a NUL byte. libpq takes a parameter as a
     * C string, so PostgreSQL would store what comes before the byte and
     * report success.
     */
    public function holdsNul(): bool;

    /**
     * @return non-empty-list<non-empty-string> the statements that create the table and its indexes
     */
    public function schema(TableName $table): array;
}
