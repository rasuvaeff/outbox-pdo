<?php

declare(strict_types=1);

namespace Rasuvaeff\OutboxPdo\Tests\Support\Sim;

use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\PublisherInterface;
use Rasuvaeff\Outbox\PublishException;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;

/**
 * Records what reached the consumer; the next call can be armed to fail.
 */
final class RecordingPublisher implements PublisherInterface
{
    public readonly EffectLedger $delivered;

    public readonly EffectLedger $calls;

    /** @var array<string, true> */
    public array $terminallyRejected = [];

    private ?string $armed = null;

    /** @var (\Closure(OutboxMessage): void)|null */
    private ?\Closure $during = null;

    public function __construct()
    {
        $this->delivered = new EffectLedger();
        $this->calls = new EffectLedger();
    }

    public function arm(string $failure): void
    {
        $this->armed = $failure;
    }

    /**
     * One-shot: runs while the next message is being published, before the
     * armed failure (if any) — the window in which a slow worker's claim is
     * released, taken over, or its row deleted.
     *
     * @param \Closure(OutboxMessage): void $during
     */
    public function interrupt(\Closure $during): void
    {
        $this->during = $during;
    }

    public function disarm(): void
    {
        $this->armed = null;
        $this->during = null;
    }

    #[\Override]
    public function publish(OutboxMessage $message): void
    {
        $this->calls->record($message->getId());
        $failure = $this->armed;
        $this->armed = null;
        $during = $this->during;
        $this->during = null;

        if ($during instanceof \Closure) {
            $during($message);
        }

        if ($failure === 'terminal') {
            $this->terminallyRejected[$message->getId()] = true;
        }

        match ($failure) {
            null => $this->delivered->record($message->getId()),
            'retryable' => throw new PublishException('injected retryable failure', $message),
            'terminal' => throw PublishException::terminal('injected terminal failure', $message),
            default => throw new \LogicException('injected publisher bug'),
        };
    }
}
