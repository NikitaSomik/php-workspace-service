<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What the services' fanout exchange received, decoded by the transport's own serializer, as
 * Meet and Transcript would read it.
 */
final readonly class AccessSignalExchange
{
    public function __construct(
        private InMemoryTransport $exchange,
    ) {
    }

    /** @return list<object> */
    public function sentSignals(): array
    {
        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->exchange->getSent());
    }
}
