<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Internal;

/**
 * @internal
 */
final readonly class SqliteDialect implements Dialect
{
    private const int CONSTRAINT = 19;

    #[\Override]
    public function quote(string $identifier): string
    {
        return '"' . $identifier . '"';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    #[\Override]
    public function upsertClause(array $columns): string
    {
        $assignments = [];

        foreach ($columns as $column) {
            $assignments[] = sprintf('%1$s = excluded.%1$s', $this->quote($column));
        }

        return 'ON CONFLICT ("id") DO UPDATE SET ' . implode(', ', $assignments);
    }

    #[\Override]
    public function skipLockedClause(): ?string
    {
        return null;
    }

    #[\Override]
    public function skipLockedIsolation(): ?string
    {
        return null;
    }

    #[\Override]
    public function holdsNul(): bool
    {
        return true;
    }

    /**
     * A deferred transaction that reads and then writes cannot wait for
     * another writer: SQLite fails it at once, whatever the busy timeout.
     * `IMMEDIATE` takes the write lock up front, where the timeout applies.
     */
    #[\Override]
    public function writeLockBegin(): string
    {
        return 'BEGIN IMMEDIATE';
    }

    /**
     * SQLite names the database on the index and the bare table after `ON`:
     * `CREATE INDEX "aux"."idx" ON "t"`.
     */
    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        // SQLITE_CONSTRAINT covers NOT NULL and CHECK as well; the text tells them apart
        return ($failure->errorInfo[1] ?? null) === self::CONSTRAINT && str_contains($failure->getMessage(), 'UNIQUE constraint failed');
    }

    #[\Override]
    public function schema(TableName $table): array
    {
        $name = $this->quoteTable($table);
        $bare = $this->quote($table->table);
        $index = fn(string $suffix): string => ($table->schema === null ? '' : $this->quote($table->schema) . '.')
            . $this->quote(sprintf('idx_%s_%s', $table->forIndexName(), $suffix));

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    "id" varchar(255) NOT NULL PRIMARY KEY,
                    "type" varchar(255) NOT NULL,
                    "payload" text NOT NULL,
                    "status" varchar(16) NOT NULL,
                    "created_at" varchar(30) NOT NULL,
                    "attempts" integer NOT NULL DEFAULT 0,
                    "last_attempt_at" varchar(30),
                    "aggregate_id" varchar(255),
                    "claimed_by" varchar(64),
                    "claimed_at" varchar(30),
                    "priority" smallint NOT NULL DEFAULT 0
                )
                SQL,
            sprintf('CREATE INDEX %s ON %s ("status", "type", "created_at")', $index('pending'), $bare),
            sprintf('CREATE INDEX %s ON %s ("status", "claimed_at")', $index('processing'), $bare),
            sprintf('CREATE INDEX %s ON %s ("status", "priority" DESC, "created_at")', $index('priority'), $bare),
        ];
    }
}
