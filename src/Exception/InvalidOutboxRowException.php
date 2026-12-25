<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Exception;

/**
 * A row of the outbox table does not describe a message: a column is missing,
 * has the wrong type, or holds a value the core rejects.
 *
 * @api
 */
final class InvalidOutboxRowException extends \InvalidArgumentException {}
