<?php

declare(strict_types=1);

namespace App\Shared\Messaging;

use App\Shared\Contract\Fact;
use App\Shared\Contract\Signal;
use App\Shared\Http\RequestId;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

/**
 * Call it inside the transaction of the change: the fact is written to the outbox with the
 * change and leaves only if the change commits (ADR 0040).
 */
final readonly class EventPublisher
{
    public function __construct(
        private MessageBusInterface $eventBus,
        private RequestStack $requestStack,
    ) {
    }

    public function publish(Fact|Signal $message): void
    {
        $request = $this->requestStack->getMainRequest();

        // Without a request Messenger correlates the message itself: by its own id, or by the
        // correlation id of the message being handled (ADR 0048).
        if (null === $request) {
            $this->eventBus->dispatch($message);

            return;
        }

        $this->eventBus->dispatch($message, [new CorrelationStamp(RequestId::of($request))]);
    }
}
