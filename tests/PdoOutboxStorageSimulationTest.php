<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests;

use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\OutboxPdo\Tests\Support\Sim\OutboxClusterMachine;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Deterministic simulation: two workers, one table, virtual time and
 * one-shot storage and publisher faults chosen by the seed.
 */
#[Test]
#[Covers(PdoOutboxStorage::class)]
final class PdoOutboxStorageSimulationTest
{
    #[Property(runs: 100, timeoutMs: 5000)]
    public function everyRecordedMessageSettlesWhateverFailsOnce(RuleSequence $sequence): void
    {
        $machine = null;

        $sequence->run(factory: static function () use (&$machine): OutboxClusterMachine {
            return $machine = new OutboxClusterMachine();
        });

        \assert($machine instanceof OutboxClusterMachine);
        Classify::when($machine->faults->fired() !== [], label: 'a storage fault fired');
        Classify::when($machine->publisher->delivered->duplicates() !== [], label: 'a message delivered twice');
        Classify::when($machine->forgotten !== [], label: 'a message was erased');
        $machine->drain();

        Assert::same($machine->unsettled(), []);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function everyRecordedMessageSettlesWhateverFailsOnceGenerators(): array
    {
        return ['sequence' => Gen::rules(OutboxClusterMachine::class, minLength: 0, maxLength: 120)];
    }
}
