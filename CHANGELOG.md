# Changelog

## 0.1.1 — 2026-12-25

- On MySQL and MariaDB `id`, `type` and `aggregate_id` are `varbinary` in the schema `OutboxSchema` gives, so they are compared byte for byte. As `varchar` under the default collation they ignored case and accents: message `mail:7` replaced `Mail:7`, a claim filtered by one type handed out another, and `deleteByAggregate()` deleted the messages of another aggregate (#2). A table created by 0.1.0 needs `ALTER TABLE outbox MODIFY id varbinary(255) NOT NULL, MODIFY type varbinary(255) NOT NULL, MODIFY aggregate_id varbinary(255)`. PostgreSQL and SQLite were not affected.

## 0.1.0 — 2026-12-25

- Initial release: `PdoOutboxStorage` for `rasuvaeff/outbox` ^0.1 on SQLite, MySQL, MariaDB and PostgreSQL over the application's own `PDO` connection, and `OutboxSchema` with the DDL of the table, which is the one `rasuvaeff/yii3-outbox-db` creates.
