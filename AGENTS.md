# AGENTS.md — outbox-pdo

Guidance for AI agents working on this package. Read before changing code.

## What this is

Storage for `rasuvaeff/outbox` over a plain `\PDO` connection: SQLite, MySQL,
MariaDB and PostgreSQL. No framework and no database abstraction layer.
Namespace: `Rasuvaeff\OutboxPdo`.

Public API:
- `PdoOutboxStorage implements ManageableStorageInterface` — every method of
  the core's `StorageInterface` and `ManageableStorageInterface`.
- `OutboxSchema` — the DDL of the table as statements: `forDriver()`,
  `forConnection()`, `create()`.
- `Exception\InvalidOutboxRowException`, `Exception\OutboxWriteOutsideTransactionException`.

Internal (`Internal\`, `@internal`): `Dialect` and its three implementations
(`SqliteDialect`, `MysqlDialect`, `PgsqlDialect`), `Dialects` (driver name →
dialect), `RowMapper`, `TableName`.

The core contracts live in `rasuvaeff/outbox`; the scenarios the storage must
pass live in `rasuvaeff/outbox-testing`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **The connection belongs to the application.** The storage opens no
   connection, changes no attribute, and never commits or rolls back a
   transaction it did not open (`atomically()` returns early when
   `inTransaction()` is true). A message must commit with the business rows;
   anything that ends the caller's transaction breaks that.
4. **A worker's write never inserts and never overrides.** `release()`,
   `markFailed()`, `markPublished()` and `markPublishedBatch()` are an `UPDATE`
   or a `DELETE` with a `WHERE`; `release()` and `markFailed()` carry the claim
   token in it; every outcome carries the id. `tests/StorageContractTest.php`
   fails when this breaks.
5. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer test:integration
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **The table works for `rasuvaeff/yii3-outbox-db` and the other way round.**
  Same columns, defaults and indexes on all four databases; on MySQL and
  MariaDB three types differ (next item). A schema change here is a change
  for both packages: run each storage against the other's table on MySQL,
  MariaDB and PostgreSQL before releasing.
- **`id`, `type` and `aggregate_id` are bytes on MySQL and MariaDB**
  (`varbinary`). A `varchar` compares by the table's collation, and the
  defaults of both servers ignore case and accents: `mail:7` replaced
  `Mail:7`, the type filter handed out other types, `deleteByAggregate()`
  deleted other aggregates (0.1.0, #2). No binary collation has the same name
  on both servers, hence the type. Do not "align" the types with
  `yii3-outbox-db`; the three "differ only in case" scenarios of
  `outbox-testing` fail on its `varchar` columns.
- **Database differences live in `Internal\*Dialect`, not in the storage.**
  `PdoOutboxStorage` holds no `if ($driver === …)`. A new difference is a new
  `Dialect` method with three implementations and a line in `DialectsTest`.
- **A plain claim opens no transaction on server databases.** It is three
  statements and the `status = 'pending'` guard in the `UPDATE` decides. Do
  not wrap it "for safety": under REPEATABLE READ, MariaDB 11.6.2+ fails the
  `UPDATE` with error 1020 when a selected row changed after the snapshot.
- **A `skipLocked` claim needs its transaction**: the row locks must live
  until the `UPDATE`. On MySQL and MariaDB it runs READ COMMITTED
  (`MysqlDialect::skipLockedIsolation()`), set before the transaction begins.
  Only the `mariadb` leg of `database-integration` sees a regression here.
- **A claim on SQLite runs in `BEGIN IMMEDIATE`.** A deferred transaction
  that reads and then writes fails at once when another writer is active,
  whatever the busy timeout; without any transaction every worker selects the
  same head of the queue and all but one lose. `IMMEDIATE` makes them wait.
- **A transaction begun by a statement is ended by a statement.** Before PHP
  8.4 `PDO::inTransaction()` and `PDO::commit()` do not see a `BEGIN IMMEDIATE`
  sent with `exec()` on SQLite, so `atomically()` ends it with `COMMIT` or
  `ROLLBACK` through `exec()` too. The local image is PHP 8.5; run the Unit
  suite in `php:8.3-cli` after touching `atomically()`.
- **The claim repeats its selection** (`CLAIM_ROUNDS`) when a rival took every
  candidate. An empty answer must mean "nothing is ready": a worker that
  loops until empty would otherwise stop on a non-empty queue. Five rounds were
  not enough for eight workers. Inside the caller's transaction the limit stays
  at five (`CLAIM_ROUNDS_IN_A_TRANSACTION`): under REPEATABLE READ the snapshot
  never changes, so do not make the loop endless.
- **An empty `SKIP LOCKED` selection is repeated without the lock**, only in the
  storage's own transaction. MySQL and MariaDB may lock every matching row for
  the sort. In the caller's transaction a plain read is a snapshot, and the
  `UPDATE` after it can fail with error 1020 on MariaDB.
- **Every statement goes through `execute()`.** It throws when the driver
  answers `false` (pdo_pgsql with emulated prepares does so without an error)
  and refuses a NUL byte where the database would cut the value
  (`Dialect::holdsNul()`).
- **Cleanup never replaces the failure.** `COMMIT` is inside the `try`: SQLite
  leaves the transaction open when it refuses one. Errors of `ROLLBACK` and of
  the savepoint are dropped, and `DuplicateMessageException` is thrown only when
  the batch was really undone.
- **`claimReady()` must keep taking exhausted messages.** The
  `attempts >= ?` disjunct is not an optimisation: a message out of attempts
  can only be marked `Failed`, and `Processor` can only fail what the claim
  returned.
- **`releaseStaleClaims()` repeats the staleness predicate in its `UPDATE`.**
  Selecting ids and updating them are two statements; without the predicate a
  row released and claimed again in between would lose its live claim.
- **The fences rest on the row count of an `UPDATE`.** MySQL counts changed
  rows rather than matched ones, which is safe only because every outcome
  changes `status`. An application that sets `PDO::MYSQL_ATTR_FOUND_ROWS`
  changes nothing here for the same reason.
- **`saveBatch()` inserts 500 rows a statement** (eleven parameters a row;
  SQLite accepts 32,766, PostgreSQL 65,535) and is all-or-nothing: its own
  transaction, or the savepoint `outbox_batch` inside the caller's. The
  savepoint is what takes the earlier inserts back when a later one collides,
  and what keeps a PostgreSQL transaction usable after the failed statement.
  A collision becomes the core's `DuplicateMessageException`
  (`Dialect::isDuplicateKey()`); an id twice in the list is refused in PHP
  before any statement, so it can be named.
- **The storage has no clock** (outbox 1.0). `claimReady()` stamps the claim
  with the `$now` it is given and builds the readiness condition from the map
  of thresholds: `thresholdCondition()` emits one `attempts`-range per key —
  the first without a lower bound, the last without an upper one — and `1 = 1`
  for an empty map. Do not read only the first entry: with the core's
  `RetryPolicy` that passes today and breaks with a growing delay.
- **`save()` on MySQL is `INSERT … ON DUPLICATE KEY UPDATE col = VALUES(col)`.**
  MariaDB has no row-alias form. Do not turn it into `INSERT … SELECT`:
  MariaDB then stores a `TEXT` value's length modulo 65,536 without an error.
- **Order is `priority DESC, created_at ASC` wherever a list leaves the
  storage**, including the read-back by token, which sets the order of the
  batch a worker receives.
- Datetimes are stored as `Y-m-d H:i:s` strings in UTC.
- `Internal\RowMapper` rejects corrupt rows with `InvalidOutboxRowException`;
  never coerce bad data silently.
- Identifier patterns are anchored with `\z`, not `$`.
- **The Unit suite covers the storage on in-memory SQLite**, so `composer
  build` and Infection see it. `tests/Support/SpyPdo` can name another driver:
  the storage then takes that driver's paths while SQLite executes the
  statements, with the locking clause and the isolation statement recorded
  and kept from the engine. That is how the `skipLocked` path is covered
  without a server.
- **The Integration suite is where the SQL meets real servers.** Without
  `OUTBOX_TEST_DB` it runs on a SQLite file; with `mysql`, `mariadb` or
  `pgsql` on a live server (`OUTBOX_TEST_MYSQL_PORT`, `OUTBOX_TEST_MARIADB_PORT`,
  `OUTBOX_TEST_PGSQL_PORT`; database `outbox`, password `outbox`). The plain
  `composer:2` image has neither `pdo_mysql` nor `pdo_pgsql`.
  `parallelProcessesShareOneQueueWithoutTakingAMessageTwice` starts four PHP
  processes (`tests/Support/claim-worker.php`) on one queue.
- A scenario count change in `rasuvaeff/outbox-testing` changes the number of
  datasets in both suites.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build` and `composer test:integration`; if the change
  touches SQL, run the Integration suite on MySQL, MariaDB and PostgreSQL too.
  If it affects public API or release safety, also run `make release-check`.
  Paste the output.
