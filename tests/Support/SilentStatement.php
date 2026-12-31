<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Support;

/**
 * Answers `execute()` with false and throws nothing, as pdo_pgsql does with
 * emulated prepares for a string that is not valid UTF-8.
 */
final class SilentStatement extends \PDOStatement
{
    private function __construct() {}

    #[\Override]
    public function execute(?array $params = null): bool
    {
        return false;
    }
}
