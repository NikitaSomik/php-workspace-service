<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messaging;

use App\Shared\Messaging\EventPublisher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

final class EventPublisherTest extends TestCase
{
    private function busThatThrows(\Throwable $exception): MessageBusInterface
    {
        return new class($exception) implements MessageBusInterface {
            public function __construct(private readonly \Throwable $exception)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw $this->exception;
            }
        };
    }

    #[Test]
    public function factThatCannotBeWrittenShouldFailTheCaller(): void
    {
        $publisher = new EventPublisher($this->busThatThrows(new TransportException('The outbox could not be written.')));

        $this->expectException(TransportException::class);

        $publisher->publish(new \stdClass());
    }

    #[Test]
    public function failureOfAListenerShouldNotBeHidden(): void
    {
        $publisher = new EventPublisher($this->busThatThrows(new \LogicException('A listener failed.')));

        $this->expectException(\LogicException::class);

        $publisher->publish(new \stdClass());
    }
}
