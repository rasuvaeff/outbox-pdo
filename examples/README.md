# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `transactional_order.php` | an order and its event in one PDO transaction: a rolled back order leaves no message, a committed one is delivered by `Processor` | No |
| `schema.php` | the DDL of the outbox table for SQLite, MySQL/MariaDB and PostgreSQL, ready for a migration | No |

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/transactional_order.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/schema.php app.outbox
```
