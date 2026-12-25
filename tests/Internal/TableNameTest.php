<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Internal;

use Rasuvaeff\OutboxPdo\Internal\TableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(TableName::class)]
final class TableNameTest
{
    public function aBareNameHasNoSchema(): void
    {
        $name = new TableName('outbox_v2');

        Assert::same([$name->schema, $name->table, $name->forIndexName()], [null, 'outbox_v2', 'outbox_v2']);
    }

    public function aQualifiedNameIsSplit(): void
    {
        $name = new TableName('_app.Outbox');

        Assert::same([$name->schema, $name->table, $name->forIndexName()], ['_app', 'Outbox', '_app_Outbox']);
    }

    #[DataProvider('invalidProvider')]
    public function rejectsWhatIsNotAnIdentifier(string $name): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(sprintf('Invalid table name "%s"', $name));

        new TableName($name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'leading digit' => ['1outbox'];
        yield 'quote' => ['out"box'];
        yield 'space' => ['out box'];
        yield 'statement' => ['outbox; DROP TABLE users'];
        yield 'three parts' => ['a.b.c'];
        yield 'empty schema' => ['.outbox'];
        yield 'empty table' => ['app.'];
        yield 'digit after the dot' => ['app.1outbox'];
        yield 'trailing newline' => ["outbox\n"];
        yield 'leading newline' => ["\noutbox"];
    }
}
