<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

/**
 * Does what worker-outbox does: the received stamp of the outbox makes the bus forward the
 * message to its transport instead of handling it.
 */
final readonly class OutboxRelay
{
    private const string OUTBOX = 'async.outbox';
    private const int MAX_MESSAGES = 100;

    public function __construct(
        private ReceiverInterface&MessageCountAwareInterface&ListableReceiverInterface $outbox,
        private MessageBusInterface $eventBus,
    ) {
    }

    public function relayEverythingWaiting(): void
    {
        for ($relayed = 0; $relayed < self::MAX_MESSAGES; ++$relayed) {
            $envelopes = [...$this->outbox->get()];
            if ([] === $envelopes) {
                return;
            }

            foreach ($envelopes as $envelope) {
                $this->eventBus->dispatch($envelope->with(new ReceivedStamp(self::OUTBOX)));
                $this->outbox->ack($envelope);
            }
        }

        throw new \LogicException(sprintf('The outbox still holds messages after %d were relayed.', self::MAX_MESSAGES));
    }

    public function countWaiting(): int
    {
        return $this->outbox->getMessageCount();
    }

    /**
     * The envelopes the outbox holds, as worker-outbox would read them, left where they are.
     *
     * @return list<Envelope>
     */
    public function waiting(): array
    {
        return array_values([...$this->outbox->all(self::MAX_MESSAGES)]);
    }
}
