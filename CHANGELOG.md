# Changelog

## 0.2.1 — 2026-12-31

- **Fixed:** on SQLite a refused `COMMIT` ("database is locked") left the transaction open: everything the process wrote afterwards joined it and was lost with the connection. The transaction is rolled back now (#9).
- **Fixed:** on PostgreSQL a value with a NUL byte was cut at the byte without an error: a payload lost its end, two ids became one row, `deleteByAggregate()` could delete the messages of another aggregate. Such a value is refused with `InvalidArgumentException` before anything is sent. Encode binary payloads (#9).
- **Fixed:** with emulated prepares on PostgreSQL `save()` returned normally although the driver had refused the statement and nothing was stored. That is a `PDOException` now (#9).
- **Fixed:** an error of the cleanup no longer replaces the failure that caused it. After a deadlock on MySQL inside the caller's transaction `saveBatch()` threw "SAVEPOINT does not exist" instead of error 1213. `DuplicateMessageException` is thrown only when the batch was really undone (#9).
- **Fixed:** `claimReady()` answered with an empty list while messages were ready: with `skipLocked` on MySQL and MariaDB when another worker held all matching rows, and without it after five lost rounds. It looks again without the lock, and up to 100 times. Inside the caller's transaction neither is possible, see README (#9).
- The documentation of `releaseStaleClaims()` no longer says that the retry policy caps how often a message comes back, and README shows how to take out a message that kills its worker.
- **Tests:** a deterministic simulation of two workers on one SQLite table: one-shot storage and publisher faults, a claim that expires during a delivery, a message erased during a delivery.

## 0.2.0 — 2026-12-25

- **Breaking: needs `rasuvaeff/outbox` ^1.0.** `claimReady()` takes the moment of the call and a map of thresholds per attempt count, and builds its readiness condition from the map.
- **Breaking: the constructor has no `clock` argument.** A claim is stamped with the moment passed to `claimReady()`, so the thresholds and the age of a claim are measured by one clock. Remove `clock:` from the call; `psr/clock` is no longer required.
- `saveBatch()` refuses a repeated id with the core's `DuplicateMessageException` instead of the driver's `PDOException`, and records nothing of the batch. Inside the caller's transaction the batch runs under a savepoint: a collision takes back the rows already inserted and leaves the transaction usable, on PostgreSQL as well. An id that occurs twice in the list is refused before any statement is sent.

## 0.1.1 — 2026-12-25

- On MySQL and MariaDB `id`, `type` and `aggregate_id` are `varbinary` in the schema `OutboxSchema` gives, so they are compared byte for byte. As `varchar` under the default collation they ignored case and accents: message `mail:7` replaced `Mail:7`, a claim filtered by one type handed out another, and `deleteByAggregate()` deleted the messages of another aggregate (#2). A table created by 0.1.0 needs `ALTER TABLE outbox MODIFY id varbinary(255) NOT NULL, MODIFY type varbinary(255) NOT NULL, MODIFY aggregate_id varbinary(255)`. PostgreSQL and SQLite were not affected.

## 0.1.0 — 2026-12-25

- Initial release: `PdoOutboxStorage` for `rasuvaeff/outbox` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over the application's own `PDO` connection, and `OutboxSchema` with the DDL of the table, which is the one `rasuvaeff/yii3-outbox-db` creates.
