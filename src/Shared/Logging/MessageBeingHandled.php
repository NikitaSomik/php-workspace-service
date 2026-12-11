<?php

declare(strict_types=1);

namespace App\Shared\Logging;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;

/**
 * The ids of the message the worker is handling, for its log records; none between messages.
 */
final class MessageBeingHandled
{
    private ?string $messageId = null;

    private ?string $correlationId = null;

    public function start(Envelope $envelope): void
    {
        $this->messageId = $envelope->last(MessageIdStamp::class)?->getId();
        $this->correlationId = $envelope->last(CorrelationStamp::class)?->getId();
    }

    public function end(): void
    {
        $this->messageId = null;
        $this->correlationId = null;
    }

    public function messageId(): ?string
    {
        return $this->messageId;
    }

    public function correlationId(): ?string
    {
        return $this->correlationId;
    }
}
