<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Internal;

/**
 * @internal
 */
final readonly class Dialects
{
    /**
     * @param mixed $driver a PDO driver name; anything but a supported name is refused
     *
     * @throws \InvalidArgumentException for a driver the package has no SQL for
     */
    public static function forDriver(mixed $driver): Dialect
    {
        return match ($driver) {
            'sqlite' => new SqliteDialect(),
            'mysql' => new MysqlDialect(),
            'pgsql' => new PgsqlDialect(),
            default => throw new \InvalidArgumentException(sprintf(
                'Unsupported PDO driver "%s"',
                \is_string($driver) ? $driver : get_debug_type($driver),
            )),
        };
    }

    /**
     * @throws \InvalidArgumentException for a driver the package has no SQL for
     */
    public static function forConnection(\PDO $pdo): Dialect
    {
        return self::forDriver($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
    }
}
