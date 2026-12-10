<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use App\Shared\Contract\Fact;
use App\Shared\Contract\Signal;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Call it inside the transaction of the change: the fact is written to the outbox with the
 * change and leaves only if the change commits (ADR 0040).
 */
final readonly class EventPublisher
{
    public function __construct(
        private MessageBusInterface $eventBus,
    ) {
    }

    public function publish(Fact|Signal $message): void
    {
        $this->eventBus->dispatch($message);
    }
}
