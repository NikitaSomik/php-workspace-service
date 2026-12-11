<?php

declare(strict_types=1);

namespace App\Shared\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;

/**
 * Stamps every log record written while the worker handles a message with the message's id
 * and its correlation id, the id of the request it came from (ADR 0048).
 *
 * The message's id is the one the inbox records, not the transport's row id Messenger puts in
 * the context as `message_id`.
 */
#[AsMonologProcessor]
final readonly class MessageIdProcessor
{
    public function __construct(
        private MessageBeingHandled $messageBeingHandled,
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $messageId = $this->messageBeingHandled->messageId();
        if (null !== $messageId) {
            $record->extra['message_id'] = $messageId;
        }

        $correlationId = $this->messageBeingHandled->correlationId();
        if (null !== $correlationId) {
            $record->extra['correlation_id'] = $correlationId;
        }

        return $record;
    }
}
