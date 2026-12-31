# rasuvaeff/outbox-pdo

[![Stable Version](https://poser.pugx.org/rasuvaeff/outbox-pdo/v/stable)](https://packagist.org/packages/rasuvaeff/outbox-pdo)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/outbox-pdo/downloads)](https://packagist.org/packages/rasuvaeff/outbox-pdo)
[![Build](https://github.com/rasuvaeff/outbox-pdo/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/outbox-pdo/actions)
[![Static analysis](https://github.com/rasuvaeff/outbox-pdo/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/outbox-pdo/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/outbox-pdo/level.svg)](https://shepherd.dev/github/rasuvaeff/outbox-pdo)
[![License](https://poser.pugx.org/rasuvaeff/outbox-pdo/license)](https://packagist.org/packages/rasuvaeff/outbox-pdo)

[English version](README.md)

Хранилище для [`rasuvaeff/outbox`](https://github.com/rasuvaeff/outbox) поверх
обычного соединения `PDO`: SQLite, MySQL, MariaDB и PostgreSQL, без слоя
абстракции базы данных и без фреймворка.

> Пользуетесь AI-ассистентом? В [llms.txt](llms.txt) лежит компактный справочник по API.

## Требования

- PHP 8.3+
- `ext-pdo` и драйвер вашей базы: `pdo_sqlite`, `pdo_mysql` или `pdo_pgsql`
- `rasuvaeff/outbox` ^1.0
- SQLite 3.24+, MySQL 8.0+, MariaDB 10.6+ или PostgreSQL 9.5+

## Установка

```bash
composer require rasuvaeff/outbox-pdo
```

## Использование

Передайте хранилищу то соединение, через которое приложение пишет свои
данные. Сообщение, записанное внутри транзакции этого соединения,
фиксируется или откатывается вместе с бизнес-данными. В этом весь смысл
паттерна outbox, и со вторым соединением его не получить.

```php
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;

// соединение, которым приложение уже пользуется
$pdo = new PDO('pgsql:host=db;dbname=shop', 'shop', $password);

// один раз: создаёт таблицу и индексы
OutboxSchema::create($pdo);

$storage = new PdoOutboxStorage(pdo: $pdo);
$outbox = new Outbox($storage, $clock);

$pdo->beginTransaction();
$pdo->prepare('INSERT INTO orders (id, total) VALUES (?, ?)')->execute([$id, $total]);
$outbox->record(type: 'order.placed', payload: $json, aggregateId: 'order:' . $id);
$pdo->commit();
```

Воркер забирает и доставляет сообщения через `Processor` ядра:

```php
use Rasuvaeff\Outbox\Processor;
use Rasuvaeff\Outbox\RetryPolicy;

$processor = new Processor($storage, $publisher, new RetryPolicy(), $clock);
$result = $processor->process();
```

### Конструктор

| Аргумент | По умолчанию | Смысл |
|---|---|---|
| `pdo` | — | соединение приложения; обязателен режим `PDO::ERRMODE_EXCEPTION` (по умолчанию с PHP 8.0) |
| `table` | `outbox` | имя таблицы, можно `schema.table`; проверяется как идентификатор |
| `deletePublished` | `false` | удалять подтверждённую строку, а не оставлять её как `Published` |
| `requireTransaction` | `false` | `save()` и `saveBatch()` бросают `OutboxWriteOutsideTransactionException`, если транзакция не открыта |
| `skipLocked` | `false` | захват через `FOR UPDATE SKIP LOCKED`; на SQLite недоступен |

`PdoOutboxStorage` реализует и `StorageInterface`, и
`ManageableStorageInterface` ядра, поэтому закрывает и сторону оператора:
статистику, повторную постановку, зависшие захваты и очистку.

### Схема

Пакет не запускает миграций. `OutboxSchema` отдаёт готовые команды, а
выполняете вы их тем инструментом, которым уже пользуетесь:

```php
foreach (OutboxSchema::forDriver('mysql', 'outbox') as $statement) {
    echo $statement, ";\n";
}
```

| Метод | Возвращает |
|---|---|
| `OutboxSchema::forDriver(string $driver, string $table = 'outbox')` | команды для `sqlite`, `mysql` (MySQL и MariaDB) или `pgsql` |
| `OutboxSchema::forConnection(PDO $pdo, string $table = 'outbox')` | команды для базы, к которой подключено соединение |
| `OutboxSchema::create(PDO $pdo, string $table = 'outbox')` | ничего; выполняет команды, падает, если таблица уже есть |

У таблицы те же колонки и индексы, что у таблицы из миграций
`rasuvaeff/yii3-outbox-db`. Оба хранилища могут работать с одними строками, и
переход с одного на другое не требует переноса данных.

На MySQL и MariaDB колонка `payload` имеет тип `longtext`; на остальных базах
`text` не ограничен.

Отличие одно и только на MySQL и MariaDB: `id`, `type` и `aggregate_id` здесь
имеют тип `varbinary`, а там `varchar`. При сравнении по умолчанию на обоих
серверах `varchar` не различает регистр и диакритику, поэтому сообщение
`mail:7` заменяет `Mail:7`, захват с фильтром `order.created` выдаёт
`Order.Created`, а `deleteByAggregate(['user:1'])` удаляет сообщения `User:1`.
Если ваша таблица создана тем пакетом или версией 0.1.0 этого, сделайте три
колонки двоичными:

```sql
ALTER TABLE outbox
    MODIFY id varbinary(255) NOT NULL,
    MODIFY type varbinary(255) NOT NULL,
    MODIFY aggregate_id varbinary(255);
```

### Транзакции

| Вызов | Транзакция |
|---|---|
| `save()` | своей нет: одна команда, в транзакции вызывающего, если она открыта |
| `saveBatch()` | своя, если транзакция не открыта; внутри транзакции вызывающего — savepoint. В обоих случаях вставки до 500 строк остаются все или ни одна: повторный id откатывает весь батч и оставляет транзакцию вызывающего рабочей, в том числе на PostgreSQL |
| `claimReady()` на MySQL, MariaDB, PostgreSQL | нет: три команды, кто получит строку, решает условие в `UPDATE` |
| `claimReady()` с `skipLocked` | транзакция вызывающего, если она открыта, иначе своя (READ COMMITTED на MySQL и MariaDB) |
| `claimReady()` на SQLite | транзакция вызывающего, если она открыта, иначе своя `BEGIN IMMEDIATE` |
| все остальные вызовы | нет: одна команда с условием либо выборка и обновление с условием |

Хранилище никогда не фиксирует и не откатывает транзакцию, которую открыло
не оно.

Открывайте транзакции через `PDO::beginTransaction()`. До PHP 8.4 PDO не
видит на SQLite транзакцию, начатую командой `BEGIN`, и хранилище её тоже не
видит.

Запускайте воркер вне транзакции. Внутри неё захваченные строки не видны
оператору до фиксации, а на MariaDB захват при уровне REPEATABLE READ по
умолчанию может упасть с ошибкой 1020.

### Объект PDO внутри фреймворка

Давайте хранилищу объект `\PDO` того соединения, через которое пишет ваш код:
`$connection->getNativeConnection()` в Doctrine DBAL,
`DB::connection()->getPdo()` в Laravel. Сообщение, записанное через другое соединение, коммитится само по себе, вне бизнес-транзакции, — и ничего не падает.

Хранилище держит тот объект, с которым его создали, а фреймворк при
переподключении этот объект заменяет: Laravel — после потери соединения,
Doctrine DBAL — после `close()`. Хранилище, созданное до переподключения,
остаётся с соединением, которым фреймворк уже не пользуется. В коротком запросе
это не проявляется. В долгоживущем процессе — воркер очереди, Octane,
RoadRunner — не держите хранилище синглтоном: создавайте его на задачу или на
запрос (`scoped()` в контейнере Laravel) из объекта PDO, который соединение
держит в этот момент.

### Параллельная работа

Два воркера никогда не получают одно сообщение: в захватывающем `UPDATE`
стоит `status = 'pending'`, и строка достаётся тому, кто обновил её первым.
Если соперник забрал всех кандидатов, которых захват только что выбрал,
выбор повторяется до 100 раз; пустой ответ означает, что готовых сообщений
не было. Внутри вашей транзакции он повторяется до пяти раз, потому что при
REPEATABLE READ транзакция всё время видит одни и те же строки: там пустой
ответ может значить и то, что соперники успели раньше.

`skipLocked: true` дополнительно не даёт воркерам выбирать одних и тех же
кандидатов, что важно при многих воркерах и маленьких пачках. MySQL и MariaDB
для сортировки могут заблокировать все подходящие строки, а не только
возвращаемые. Поэтому захват, для которого всё оказалось заблокировано, ищет
ещё раз без блокировки и ждёт другого воркера. Внутри вашей транзакции он не
ищет повторно и может вернуть пустой список.

У SQLite одна блокировка записи на всю базу. Задайте соединению время
ожидания (`PDO::ATTR_TIMEOUT`), чтобы пишущий процесс ждал другого, а не
падал сразу.

**Сообщение, которое убивает воркер.** `releaseStaleClaims()` не тратит попытку,
поэтому политика повторов не остановит сообщение, на котором воркер каждый раз
падает, например из-за памяти. Оно возвращается бесконечно вместе с сообщениями
из той же пачки. Его id снова и снова появляется в `findStaleClaims()`.
Переведите его в `Failed` вручную, затем верните остальные:

```php
$message = $storage->getById($id);

if ($message !== null) {
    $storage->markFailed($message);
}

$storage->releaseStaleClaims($threshold);
```

Чем меньше пачка, тем меньше соседей задерживается; при пачке из одного
сообщения зависает только оно само, так его и можно найти.

### Ошибки

| Исключение | Когда |
|---|---|
| `InvalidArgumentException` | неверное имя таблицы, неподдерживаемый драйвер, соединение без исключений при ошибках, `skipLocked` на SQLite, значение с нулевым байтом на PostgreSQL |
| `Exception\OutboxWriteOutsideTransactionException` | включён `requireTransaction`, а сообщение записывается без открытой транзакции |
| `Exception\InvalidOutboxRowException` | строка таблицы не описывает сообщение |
| `Rasuvaeff\Outbox\DuplicateMessageException` | `saveBatch()` встретил id, который уже сохранён или дважды есть в списке; из батча не записано ничего. Id, повторённый в списке, отклоняется до первого запроса и назван в `$messageId`; для уже сохранённого база не сообщает, какая строка столкнулась |
| `PDOException` | всё остальное, о чём сообщает база, и запрос, который драйвер отклонил без ошибки |

## Безопасность

- Каждое значение уходит в базу связанным параметром. Имя таблицы —
  единственный идентификатор из конфигурации: оно проверяется по
  `/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/` и берётся в кавычки.
- Имя таблицы — это конфигурация, а не пользовательский ввод. Не собирайте
  его из запроса.
- Хранилище не меняет атрибуты соединения и не открывает своих соединений.
- Идентификаторы, типы и идентификаторы агрегатов сравниваются побайтно на
  каждой поддерживаемой базе, созданной через `OutboxSchema`.
- Содержимое сообщений хранится как есть. Шифруйте или вычищайте
  чувствительные данные до `record()`. В PostgreSQL текст не может содержать
  нулевой байт и был бы обрезан на нём, поэтому такое содержимое, id или тип
  отклоняется. Двоичные данные, в том числе `serialize()` объекта с приватными
  свойствами, кодируйте через `base64_encode()`.

## Примеры

Исполняемые скрипты лежат в [`examples/`](examples/).

## Разработка

```bash
make build        # full gate: validate + normalize + require-checker + cs + psalm + test
make cs-fix
make psalm
make test
make mutation
```

`composer build` проверяет хранилище на SQLite в памяти. Набор Integration
по умолчанию идёт на файле SQLite, а на живом сервере — когда
`OUTBOX_TEST_DB` равно `mysql`, `mariadb` или `pgsql`:

```bash
docker run -d --name outbox-mysql -p 3306:3306 -e MYSQL_DATABASE=outbox -e MYSQL_ROOT_PASSWORD=outbox mysql:8.4
docker run --rm --network host -v "$PWD":/app -w /app -e OUTBOX_TEST_DB=mysql \
  <php image with pdo_mysql and pdo_pgsql> vendor/bin/testo --suite=Integration
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
