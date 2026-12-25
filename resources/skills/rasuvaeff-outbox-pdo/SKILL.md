---
name: rasuvaeff-outbox-pdo
description: >-
  Transactional outbox storage on plain PDO with rasuvaeff/outbox-pdo —
  PdoOutboxStorage, OutboxSchema, SQLite, MySQL, MariaDB, PostgreSQL. Use when
  wiring rasuvaeff/outbox into an application without yiisoft/db, creating the
  outbox table, recording messages inside a PDO transaction, running workers
  with skipLocked, or debugging lost or duplicated messages in a project that
  has this package installed.
---

# rasuvaeff/outbox-pdo

`PdoOutboxStorage` is the storage of `rasuvaeff/outbox` over the application's
own `\PDO` connection. Namespace `Rasuvaeff\OutboxPdo\`.

## Safety rules — verify these on every change

1. **One connection for business rows and messages.** Pass the storage the
   very `PDO` object the application writes its tables through. A separate
   connection commits separately: the event is lost or announces something
   that never happened.

2. **`Outbox::record()` runs inside the business transaction.** Between
   `beginTransaction()` and `commit()` of that connection. Build the storage
   with `requireTransaction: true` in development and CI: a `record()` outside
   a transaction then throws `OutboxWriteOutsideTransactionException`.

3. **Workers run outside any transaction.** `Processor::process()` and
   `claimReady()` are not part of a business transaction. Inside one, claimed
   rows stay invisible until the commit and MariaDB may fail the claim with
   error 1020.

4. **The connection must throw on errors.** `PDO::ERRMODE_EXCEPTION` (the
   default since PHP 8.0). The constructor refuses any other mode; do not
   catch that exception and continue.

5. **The table name is configuration.** `name` or `schema.name`, never built
   from a request.

6. **Do not hand-edit the schema.** Take the statements from `OutboxSchema`.
   The table also serves `rasuvaeff/yii3-outbox-db`; a renamed column or a
   narrower `payload` breaks one of the two. On MySQL and MariaDB `id`,
   `type` and `aggregate_id` must stay `varbinary`: as `varchar` they ignore
   case, and `mail:7` silently replaces `Mail:7`.

## Wiring

```php
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;

OutboxSchema::create($pdo); // once; or paste OutboxSchema::forDriver('mysql') into a migration

$storage = new PdoOutboxStorage(pdo: $pdo, clock: $clock, requireTransaction: true);
$outbox = new Outbox($storage, $clock);

$pdo->beginTransaction();
$pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)')->execute([$id, $total]);
$outbox->record(type: 'order.placed', payload: $json, aggregateId: 'order:' . $id);
$pdo->commit();
```

Worker:

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$worker = new PdoOutboxStorage(pdo: $pdo, clock: $clock, skipLocked: true); // not on SQLite
(new Processor($worker, $publisher, new RetryPolicy(), $clock))->process();
```

## Choosing options

| Situation | Option |
|---|---|
| Several workers, small batches, MySQL 8+/MariaDB 10.6+/PostgreSQL | `skipLocked: true` |
| No audit trail of sent messages needed | `deletePublished: true` |
| Development and CI | `requireTransaction: true` |
| SQLite with more than one process | `PDO::ATTR_TIMEOUT` on the connection |
| Table in another schema | `table: 'schema.outbox'`, same name for `OutboxSchema` |

## Debugging

| Symptom | Likely cause |
|---|---|
| Event delivered, business row missing | `record()` outside the transaction, or a second connection |
| `database is locked` on SQLite | no busy timeout on the connection |
| Error 1020 on MariaDB during a claim | the worker claims inside a REPEATABLE READ transaction |
| Messages stuck in `processing` | a worker died; run `releaseStaleClaims()` on a schedule |
| A message delivered twice | at-least-once: a stale claim was released while the worker was alive; make consumers idempotent by message id |
| `claimReady()` returns less than `limit` with a full queue | rivals took part of the candidates; use `skipLocked` |
