# rasuvaeff/outbox-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/outbox-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/outbox-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/outbox-pdo/downloads)](https://packagist.org/packages/rasuvaeff/outbox-pdo)
[![Build](https://github.com/rasuvaeff/outbox-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/outbox-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/outbox-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox-pdo)
[![License](https://poser.pugx.org/rasuvaeff/outbox-pdo/license)](https://packagist.org/packages/rasuvaeff/outbox-pdo)

[Русская версия](README.ru.md)

Storage for [`rasuvaeff/outbox`](https://github.com/rasuvaeff/outbox) over a
plain `PDO` connection: SQLite, MySQL, MariaDB and PostgreSQL, with no
database abstraction layer and no framework.

> Using an AI coding assistant? [llms.txt](llms.txt) has a compact API reference you can use.

## Requirements

- PHP 8.3+
- `ext-pdo` and the driver of your database: `pdo_sqlite`, `pdo_mysql` or `pdo_pgsql`
- `rasuvaeff/outbox` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ or PostgreSQL 9.5+

## Installation

```bash
composer require rasuvaeff/outbox-pdo
```

## Usage

Give the storage the connection your application writes its business rows
through. A message recorded inside a transaction of that connection commits
or rolls back together with the business rows — that is the whole point of
the outbox pattern, and it cannot be had with a second connection.

```php
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;

// the connection the application already uses
$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// once: creates the table and its indexes
OutboxSchema::create($pdo);

$storage = new PdoOutboxStorage(pdo: $pdo);
$outbox = new Outbox($storage, $clock);

$pdo->beginTransaction();
$pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)')->execute([$id, $total]);
$outbox->record(type: 'order.placed', payload: $json, aggregateId: 'order:' . $id);
$pdo->commit();
```

A worker claims and delivers with the core's `Processor`:

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor($storage, $publisher, new RetryPolicy(), $clock);
$result = $processor->process();
```

### Constructor

| Argument | Default | Meaning |
|---|---|---|
| `pdo` | — | the application's connection; must use `PDO::ERRMODE_EXCEPTION` (the default since PHP 8.0) |
| `table` | `outbox` | table name, optionally `schema.table`; validated as an identifier |
| `deletePublished` | `false` | delete an acknowledged row instead of keeping it as `Published` |
| `requireTransaction` | `false` | `save()` and `saveBatch()` throw `OutboxWriteOutsideTransactionException` when no transaction is open |
| `skipLocked` | `false` | claim with `FOR UPDATE SKIP LOCKED`; not available on SQLite |

`PdoOutboxStorage` implements both `StorageInterface` and
`ManageableStorageInterface` of the core, so it also serves the operator's
side: statistics, requeue, stale claims and purges.

### Schema

The package runs no migrations. `OutboxSchema` gives the statements, and you
run them with the tool you already use:

```php
foreach (OutboxSchema::forDriver('mysql', 'outbox') as $statement) {
    echo $statement, ";\n";
}
```

| Method | Returns |
|---|---|
| `OutboxSchema::forDriver(string $driver, string $table = 'outbox')` | the statements for `sqlite`, `mysql` (MySQL and MariaDB) or `pgsql` |
| `OutboxSchema::forConnection(PDO $pdo, string $table = 'outbox')` | the statements for the database behind the connection |
| `OutboxSchema::create(PDO $pdo, string $table = 'outbox')` | nothing; runs the statements, fails if the table exists |

The table has the columns and indexes of the one `rasuvaeff/yii3-outbox-db`
creates with its migrations. Both storages can work on the same rows, and
moving from one to the other needs no data migration.

On MySQL and MariaDB `payload` is `longtext`; elsewhere `text` is unbounded.

One thing differs, on MySQL and MariaDB only: `id`, `type` and `aggregate_id`
are `varbinary` here and `varchar` there. Under the default collation of both
servers a `varchar` ignores case and accents, so message `mail:7` replaces
`Mail:7`, a claim filtered by `order.created` hands out `Order.Created`, and
`deleteByAggregate(['user:1'])` deletes the messages of `User:1`. If your
table was created by that package or by version 0.1.0 of this one, make the
three columns binary:

```sql
ALTER TABLE outbox
    MODIFY id varbinary(255) NOT NULL,
    MODIFY type varbinary(255) NOT NULL,
    MODIFY aggregate_id varbinary(255);
```

### Transactions

| Call | Transaction |
|---|---|
| `save()` | none of its own: one statement, in the caller's transaction when one is open |
| `saveBatch()` | its own when none is open; inside the caller's, a savepoint. Either way the inserts of up to 500 rows all stay or none does: a repeated id takes the whole batch back and leaves the caller's transaction usable, on PostgreSQL too |
| `claimReady()` on MySQL, MariaDB, PostgreSQL | none: three statements, the guard in the `UPDATE` decides who gets a row |
| `claimReady()` with `skipLocked` | the caller's when one is open, otherwise its own (READ COMMITTED on MySQL and MariaDB) |
| `claimReady()` on SQLite | the caller's when one is open, otherwise its own `BEGIN IMMEDIATE` |
| every other call | none: one guarded statement, or a select followed by a guarded update |

The storage never commits or rolls back a transaction it did not open.

Open your transactions with `PDO::beginTransaction()`. Before PHP 8.4 PDO does
not see a transaction begun with a raw `BEGIN` statement on SQLite, and
neither does the storage.

Run a worker outside any transaction. Inside one, the rows it claimed stay
invisible to the operator until the commit, and on MariaDB a claim under the
default REPEATABLE READ can fail with error 1020.

### The PDO object inside a framework

Give the storage the `\PDO` object of the connection your code writes
through: `$connection->getNativeConnection()` in Doctrine DBAL,
`DB::connection()->getPdo()` in Laravel. A message recorded through another connection commits on its own, outside the business transaction — and nothing fails.

The storage keeps the object it was constructed with, and a framework replaces
that object when it reconnects — Laravel after a lost connection, Doctrine DBAL
after `close()`. A storage built before the reconnect then holds a connection
the framework no longer uses. In a short request this does not come up. In a
long-lived process — a queue worker, Octane, RoadRunner — do not keep the
storage as a singleton: build it per job or per request (`scoped()` in
Laravel's container), from the PDO object the connection holds at that moment.

### Concurrency

Two workers never receive the same message: the `UPDATE` that claims carries
`status = 'pending'`, so a row goes to whoever updates it first. When a rival
takes every candidate a claim has just selected, the selection is repeated,
up to 100 times; an empty answer means nothing was ready. Inside your own
transaction it is repeated up to five times, because under REPEATABLE READ the
transaction keeps seeing the same rows: there an empty answer may also mean
that rivals were faster.

`skipLocked: true` additionally stops workers from choosing the same
candidates at all, which matters with many workers and small batches. MySQL and
MariaDB may lock every matching row to sort them, not only the ones they
return. A claim that finds everything locked therefore looks again without the
lock and waits for the other worker. Inside your own transaction it does not
look again and may answer with an empty list.

SQLite has one write lock for the whole database. Give the connection a busy
timeout (`PDO::ATTR_TIMEOUT`) so a writer waits for another one instead of
failing at once.

**A message that kills its worker.** `releaseStaleClaims()` spends no attempt,
so the retry policy does not stop a message that brings its worker down every
time, by memory for example. It comes back for ever, together with the messages
claimed in the same batch. Its id keeps turning up in `findStaleClaims()`. Fail
it by hand, then release the rest:

```php
$message = $storage->getById($id);

if ($message !== null) {
    $storage->markFailed($message);
}

$storage->releaseStaleClaims($threshold);
```

A smaller batch holds up fewer neighbours; with a batch of one only the message
itself is left stale, which is how to find it.

### Errors

| Exception | When |
|---|---|
| `InvalidArgumentException` | invalid table name, unsupported driver, a connection that does not throw on errors, `skipLocked` on SQLite, a value with a NUL byte on PostgreSQL |
| `Exception\OutboxWriteOutsideTransactionException` | `requireTransaction` is on and a message is recorded with no transaction open |
| `Exception\InvalidOutboxRowException` | a row of the table does not describe a message |
| `Rasuvaeff\Outbox\DuplicateMessageException` | `saveBatch()` met an id that is already stored, or twice in the list; nothing of the batch is recorded. An id repeated in the list is refused before any statement and named in `$messageId`; for a stored one the database does not say which row collided |
| `PDOException` | everything else the database reports, and a statement the driver refused without an error |

## Security

- Every value goes to the database as a bound parameter. The table name is
  the only identifier taken from configuration: it is validated against
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` and quoted.
- The table name is configuration, not user input. Do not build it from a
  request.
- The storage does not change attributes of the connection and opens no
  connection of its own.
- Ids, types and aggregate ids are compared byte for byte on every supported
  database created with `OutboxSchema`.
- Payloads are stored as given. Encrypt or redact sensitive data before
  `record()`. PostgreSQL has no NUL byte in a text value and would cut the
  value there, so such a payload, id or type is refused. Encode binary data,
  `serialize()` of an object with private properties included, with
  `base64_encode()`.

## Examples

Runnable scripts live in [`examples/`](examples/).

## Development

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` covers the storage on in-memory SQLite. The Integration
suite runs on a SQLite file by default and on a live server when
`OUTBOX_TEST_DB` is `mysql`, `mariadb` or `pgsql`:

```bash
docker run -d --name outbox-mysql -p 3306:3306 -e MYSQL_DATABASE=outbox -e MYSQL_ROOT_PASSWORD=outbox mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e OUTBOX_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
