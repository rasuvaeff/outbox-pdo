<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Support;

/**
 * A SQLite connection that records every statement the storage prepares and
 * lets a test act between two of them, as a rival connection would.
 *
 * It can also introduce itself as another driver, so the storage takes that
 * driver's paths: what SQLite cannot parse — the locking clause, the
 * isolation statement — is recorded and kept from the engine.
 */
final class SpyPdo extends \PDO
{
    /** @var list<string> */
    public array $prepared = [];

    /** @var ?\Closure(string, self): void */
    public ?\Closure $before = null;

    /** @var list<string> */
    public array $executed = [];

    /** Whether a SELECT with the locking clause finds every row locked by a rival. */
    public bool $skipsEverything = false;

    /** @var ?\Closure(string): void acts before a statement sent with exec() */
    public ?\Closure $beforeExec = null;

    public function __construct(
        private readonly string $driver = 'sqlite',
    ) {
        parent::__construct('sqlite::memory:');
    }

    #[\Override]
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === \PDO::ATTR_DRIVER_NAME ? $this->driver : parent::getAttribute($attribute);
    }

    #[\Override]
    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;

        if ($this->beforeExec instanceof \Closure) {
            ($this->beforeExec)($statement);
        }

        return str_starts_with($statement, 'SET TRANSACTION') ? 0 : parent::exec($statement);
    }

    #[\Override]
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepared[] = $query;

        if ($this->before instanceof \Closure) {
            ($this->before)($query, $this);
        }

        $found = $this->skipsEverything ? ' OFFSET 1000000' : '';

        return parent::prepare(str_replace(' FOR UPDATE SKIP LOCKED', $found, $query), $options);
    }

    /**
     * @return list<string> the statements prepared so far that start with the verb
     */
    public function preparedWith(string $verb): array
    {
        return array_values(array_filter($this->prepared, static fn(string $sql): bool => str_starts_with($sql, $verb)));
    }
}
