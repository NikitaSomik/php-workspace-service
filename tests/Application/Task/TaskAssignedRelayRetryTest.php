<?php

declare(strict_types=1);

namespace App\Tests\Application\Task;

use App\Task\Contract\TaskAssigned;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/** The relay waits out RabbitMQ for about an hour before a fact goes to `failed`; the email keeps its own retries (0040). */
#[ResetDatabase]
final class TaskAssignedRelayRetryTest extends KernelTestCase
{
    /** As the worker does: Messenger's own listener decides from the retries already made whether the message is retried. */
    private function failedOn(string $transport, int $retriesMade): WorkerMessageFailedEvent
    {
        $fact = new TaskAssigned(Uuid::v7(), Uuid::v7(), assigneeId: 2, actorId: 1);
        $event = new WorkerMessageFailedEvent(
            new Envelope($fact, [new RedeliveryStamp($retriesMade)]),
            $transport,
            new TransportException('RabbitMQ is unreachable.'),
        );

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->dispatch($event);

        return $event;
    }

    /** In milliseconds, as Messenger's strategy for the outbox computes it after that many retries. */
    private function relayWaitAfter(int $retriesMade): int
    {
        /** @var ContainerInterface $strategies */
        $strategies = static::getContainer()->get('messenger.retry_strategy_locator');
        /** @var RetryStrategyInterface $strategy */
        $strategy = $strategies->get('async.outbox');

        return $strategy->getWaitingTime(new Envelope(new \stdClass(), [new RedeliveryStamp($retriesMade)]));
    }

    #[Test]
    #[TestWith([3])]
    #[TestWith([19])]
    public function aFactTheRelayCouldNotSendShouldBeRetriedForAboutAnHour(int $retriesMade): void
    {
        self::assertTrue($this->failedOn('async.outbox', $retriesMade)->willRetry());
    }

    #[Test]
    public function theRelayShouldStartRetryingAfterASecondAndWaitAtMostFiveMinutes(): void
    {
        $waits = array_map($this->relayWaitAfter(...), range(0, 19));

        self::assertGreaterThanOrEqual(900, $waits[0]);
        self::assertLessThanOrEqual(1100, $waits[0]);
        self::assertSame(300000, max($waits));
        self::assertGreaterThan(3_400_000, array_sum($waits));
        self::assertLessThan(4_200_000, array_sum($waits));
    }

    #[Test]
    public function aFactTheRelayCouldNotSendTwentyTimesShouldGoToTheFailedTransport(): void
    {
        self::assertFalse($this->failedOn('async.outbox', retriesMade: 20)->willRetry());
    }

    #[Test]
    #[TestWith([2, true])]
    #[TestWith([3, false])]
    public function anEmailThatFailedShouldKeepItsThreeRetries(int $retriesMade, bool $retried): void
    {
        self::assertSame($retried, $this->failedOn('async', $retriesMade)->willRetry());
    }
}
