<?php

declare(strict_types=1);

namespace App\Shared\Logging;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Tells the log records which message the worker is handling, from its receipt until the
 * worker turns to the next one, so that the retry and failure records are included (ADR 0048).
 */
final readonly class MessageIdListener
{
    public function __construct(
        private MessageBeingHandled $messageBeingHandled,
    ) {
    }

    #[AsEventListener]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->messageBeingHandled->start($event->getEnvelope());
    }

    // Before Messenger's own listeners of the event, whose "Worker stopped" records belong to no message.
    #[AsEventListener(priority: 1024)]
    public function onRunning(WorkerRunningEvent $event): void
    {
        $this->messageBeingHandled->end();
    }
}
