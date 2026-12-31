<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Support\Sim;

use DateTimeImmutable;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;
use Rasuvaeff\OutboxPdo\PdoOutboxStorage;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * A {@see PdoOutboxStorage} whose calls go through one-shot {@see Faults}.
 */
final class FaultyStorage implements StorageInterface
{
    /** @var list<string> ids each lost claim reply took */
    public array $lostClaims = [];

    public function __construct(
        public readonly PdoOutboxStorage $inner,
        public readonly Faults $faults,
    ) {}

    #[\Override]
    public function save(OutboxMessage $message): void
    {
        $this->faults->around('save', fn() => $this->inner->save($message));
    }

    #[\Override]
    public function saveBatch(array $messages): void
    {
        $this->faults->around('save', fn() => $this->inner->saveBatch($messages));
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        return $this->faults->around('release', fn(): bool => $this->inner->release($message));
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->faults->around('markPublished', fn() => $this->inner->markPublishedBatch($messages));
    }

    #[\Override]
    public function findPending(array $types = [], int $limit = 1000): array
    {
        return $this->inner->findPending($types, $limit);
    }

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->faults->around('claim', fn(): array => $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $types, $limit), $this->lose(...));
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->faults->around('markPublished', fn() => $this->inner->markPublished($message));
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        return $this->faults->around('markFailed', fn(): bool => $this->inner->markFailed($message));
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        return $this->inner->getById($id);
    }

    /**
     * @param list<OutboxMessage> $claimed
     */
    private function lose(array $claimed): void
    {
        foreach ($claimed as $message) {
            $this->lostClaims[] = $message->getId();
        }
    }
}
