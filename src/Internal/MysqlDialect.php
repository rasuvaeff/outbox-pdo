<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Internal;

/**
 * MySQL and MariaDB: PDO reports both as `mysql`.
 *
 * @internal
 */
final readonly class MysqlDialect implements Dialect
{
    private const int DUPLICATE_ENTRY = 1062;

    #[\Override]
    public function quote(string $identifier): string
    {
        return '`' . $identifier . '`';
    }

    #[\Override]
    public function quoteTable(TableName $table): string
    {
        return ($table->schema === null ? '' : $this->quote($table->schema) . '.') . $this->quote($table->table);
    }

    /**
     * `VALUES(col)` rather than a row alias: MariaDB has no alias form, and
     * MySQL still accepts this one.
     */
    #[\Override]
    public function upsertClause(array $columns): string
    {
        $assignments = [];

        foreach ($columns as $column) {
            $assignments[] = sprintf('%1$s = VALUES(%1$s)', $this->quote($column));
        }

        return 'ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
    }

    #[\Override]
    public function skipLockedClause(): string
    {
        return 'FOR UPDATE SKIP LOCKED';
    }

    /**
     * Under REPEATABLE READ, MariaDB 11.6.2+ (`innodb_snapshot_isolation=ON`
     * by default) fails a statement with error 1020 as soon as a row it
     * touches changed after the transaction's snapshot. READ COMMITTED gives
     * each statement a fresh view, so the guard in the `UPDATE` decides.
     */
    #[\Override]
    public function skipLockedIsolation(): string
    {
        return 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    }

    #[\Override]
    public function holdsNul(): bool
    {
        return true;
    }

    #[\Override]
    public function writeLockBegin(): ?string
    {
        return null;
    }

    /**
     * `payload` is `longtext`: `text` holds 65,535 bytes here.
     *
     * `id`, `type` and `aggregate_id` are `varbinary`. A `varchar` compares by
     * the collation of the table, and the defaults of both servers ignore
     * case and accents: `mail:7` would replace `Mail:7`, a claim filtered by
     * one type would hand out another, and erasing one aggregate would erase
     * another. No binary collation carries the same name on both servers, so
     * the columns are bytes.
     */
    #[\Override]
    public function isDuplicateKey(\PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === self::DUPLICATE_ENTRY;
    }

    #[\Override]
    public function schema(TableName $table): array
    {
        $name = $this->quoteTable($table);
        $index = fn(string $suffix): string => $this->quote(sprintf('idx_%s_%s', $table->forIndexName(), $suffix));

        return [
            <<<SQL
                CREATE TABLE {$name} (
                    `id` varbinary(255) NOT NULL PRIMARY KEY,
                    `type` varbinary(255) NOT NULL,
                    `payload` longtext NOT NULL,
                    `status` varchar(16) NOT NULL,
                    `created_at` varchar(30) NOT NULL,
                    `attempts` int NOT NULL DEFAULT 0,
                    `last_attempt_at` varchar(30),
                    `aggregate_id` varbinary(255),
                    `claimed_by` varchar(64),
                    `claimed_at` varchar(30),
                    `priority` smallint NOT NULL DEFAULT 0
                )
                SQL,
            sprintf('CREATE INDEX %s ON %s (`status`, `type`, `created_at`)', $index('pending'), $name),
            sprintf('CREATE INDEX %s ON %s (`status`, `claimed_at`)', $index('processing'), $name),
            sprintf('CREATE INDEX %s ON %s (`status`, `priority` DESC, `created_at`)', $index('priority'), $name),
        ];
    }
}
