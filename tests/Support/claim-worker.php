<?php

declare(strict_types=1);

/**
 * One worker of the parallel-claim test: claims until the queue is empty,
 * acknowledges what it took and prints the ids, one a line.
 *
 * Arguments: DSN, user, password, skipLocked (0|1), batch size, start time
 * (a Unix timestamp every worker waits for, so they start together).
 */

use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxPdo\Tests\Support\TestDatabase;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $dsn, $user, $password, $skipLocked, $limit, $startAt] = $argv;

$storage = new PdoOutboxStorage(
    pdo: TestDatabase::open($dsn, $user === '' ? null : $user, $password === '' ? null : $password),
    skipLocked: $skipLocked === '1',
);

time_sleep_until((float) $startAt);

$threshold = new DateTimeImmutable('now', new DateTimeZone('UTC'));

while (($messages = $storage->claimReady($threshold, [1 => $threshold], 3, [], (int) $limit)) !== []) {
    foreach ($messages as $message) {
        echo $message->getId(), "\n";
    }

    $storage->markPublishedBatch($messages);
}
