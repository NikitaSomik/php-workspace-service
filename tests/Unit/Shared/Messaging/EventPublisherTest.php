<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Messaging;

use App\Shared\Contract\Fact;
use App\Shared\Http\RequestId;
use App\Shared\Messaging\EventPublisher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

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

    /** @var list<Envelope> */
    private array $dispatched = [];

    private function busThatRecords(): MessageBusInterface
    {
        return new class(function (Envelope $envelope): void {
            $this->dispatched[] = $envelope;
        }) implements MessageBusInterface {
            /** @param \Closure(Envelope): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                ($this->record)($envelope);

                return $envelope;
            }
        };
    }

    private function onlyDispatched(): Envelope
    {
        self::assertCount(1, $this->dispatched);

        return $this->dispatched[0];
    }

    private function fact(): Fact
    {
        return new class implements Fact {
        };
    }

    #[Test]
    public function factThatCannotBeWrittenShouldFailTheCaller(): void
    {
        $publisher = new EventPublisher($this->busThatThrows(new TransportException('The outbox could not be written.')), new RequestStack());

        $this->expectException(TransportException::class);

        $publisher->publish($this->fact());
    }

    #[Test]
    public function failureOfAListenerShouldNotBeHidden(): void
    {
        $publisher = new EventPublisher($this->busThatThrows(new \LogicException('A listener failed.')), new RequestStack());

        $this->expectException(\LogicException::class);

        $publisher->publish($this->fact());
    }

    #[Test]
    public function factPublishedWhileARequestIsHandledShouldBeCorrelatedWithThatRequest(): void
    {
        $request = new Request();

        (new EventPublisher($this->busThatRecords(), new RequestStack([$request])))->publish($this->fact());

        self::assertSame(RequestId::of($request), $this->onlyDispatched()->last(CorrelationStamp::class)?->getId());
    }

    #[Test]
    public function factPublishedInASubRequestShouldBeCorrelatedWithTheMainRequest(): void
    {
        $main = new Request();

        (new EventPublisher($this->busThatRecords(), new RequestStack([$main, new Request()])))->publish($this->fact());

        self::assertSame(RequestId::of($main), $this->onlyDispatched()->last(CorrelationStamp::class)?->getId());
    }

    #[Test]
    public function factPublishedWithoutARequestShouldLeaveItsCorrelationToMessenger(): void
    {
        (new EventPublisher($this->busThatRecords(), new RequestStack()))->publish($this->fact());

        self::assertNull($this->onlyDispatched()->last(CorrelationStamp::class));
    }
}
