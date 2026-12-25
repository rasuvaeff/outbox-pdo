<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Internal;

/**
 * A validated table name, optionally qualified with a schema.
 *
 * @internal
 */
final readonly class TableName
{
    private const string PATTERN = '/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/';

    public ?string $schema;

    public string $table;

    /**
     * @throws \InvalidArgumentException when the name is not a valid identifier
     */
    public function __construct(string $name)
    {
        if (preg_match(self::PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid table name "%s"', $name));
        }

        $parts = explode('.', $name);
        $this->table = array_pop($parts);
        $this->schema = array_pop($parts);
    }

    /**
     * Base for index names: a schema-qualified table cannot appear verbatim in
     * an index name, so `schema.table` becomes `schema_table`.
     */
    public function forIndexName(): string
    {
        return $this->schema === null ? $this->table : $this->schema . '_' . $this->table;
    }
}
