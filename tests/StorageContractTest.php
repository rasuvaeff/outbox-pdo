<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests;

use Psr\Clock\ClockInterface;
use Rasuvaeff\OutboxPdo\OutboxSchema;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxTesting\ManageableStorageScenario;
use Rasuvaeff\OutboxTesting\StorageContract;
use Rasuvaeff\OutboxTesting\StorageScenario;
use Testo\Assert\ExpectNoAssertions;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The contract of `rasuvaeff/outbox` storages, as `rasuvaeff/outbox-testing`
 * states it, on SQLite — under both policies for an acknowledged row.
 */
#[Test]
#[Covers(PdoOutboxStorage::class)]
final class StorageContractTest
{
    #[ExpectNoAssertions]
    #[DataProvider('scenarioProvider')]
    public function meetsTheContract(StorageScenario|ManageableStorageScenario $scenario, bool $deletePublished): void
    {
        $scenario->run(static function (ClockInterface $clock) use ($deletePublished): PdoOutboxStorage {
            $pdo = new \PDO('sqlite::memory:');
            OutboxSchema::create($pdo);

            return new PdoOutboxStorage(pdo: $pdo, clock: $clock, deletePublished: $deletePublished);
        });
    }

    /**
     * @return iterable<string, array{StorageScenario|ManageableStorageScenario, bool}>
     */
    public static function scenarioProvider(): iterable
    {
        foreach ([...StorageContract::scenarios(), ...StorageContract::manageableScenarios()] as $name => $scenario) {
            yield $name . ' (keep as Published)' => [$scenario, false];
            yield $name . ' (delete)' => [$scenario, true];
        }
    }
}
