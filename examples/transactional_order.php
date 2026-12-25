<?php

declare(strict_types=1);

/**
 * An order and its event recorded in one transaction of a plain PDO
 * connection: both commit, or neither does. Then a worker delivers what was
 * committed.
 *
 * Runs on an in-memory SQLite database; nothing to set up.
 */

use Psr\Clock\ClockInterface;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, total INTEGER NOT NULL)');

// the outbox table: run the statements here, or paste them into a migration
OutboxSchema::create($pdo);

$clock = new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
};

// requireTransaction: a record() outside a transaction throws instead of
// silently losing the guarantee
$storage = new PdoOutboxStorage(pdo: $pdo, clock: $clock, requireTransaction: true);
$outbox = new Outbox($storage, $clock);

$placeOrder = static function (int $id, int $total, bool $fail) use ($pdo, $outbox): void {
    $pdo->beginTransaction();

    try {
        $pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)')->execute([$id, $total]);
        $outbox->record(
            type: 'order.placed',
            payload: json_encode(['id' => $id, 'total' => $total], JSON_THROW_ON_ERROR),
            aggregateId: 'order:' . $id,
        );

        if ($fail) {
            throw new RuntimeException('payment declined');
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        echo "order {$id} rolled back: {$e->getMessage()}\n";
    }
};

$placeOrder(1, 500, false);
$placeOrder(2, 900, true);
$placeOrder(3, 120, false);

echo 'orders: ', $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
', pending messages: ', $storage->stats()->pending, "\n";

$publisher = new class implements PublisherInterface {
    public function publish(OutboxMessage $message): void
    {
        echo "delivered {$message->getType()} {$message->getPayload()}\n";
    }
};

$result = (new Processor($storage, $publisher, new RetryPolicy(), $clock))->process();

echo "published: {$result->published}, failed: {$result->failed}\n";
echo 'pending messages: ', $storage->stats()->pending, ', published: ', $storage->stats()->published, "\n";
