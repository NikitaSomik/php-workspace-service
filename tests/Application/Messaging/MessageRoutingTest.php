<?php

declare(strict_types=1);

namespace App\Tests\Application\Messaging;

use App\Auth\Contract\PasswordResetRequested;
use App\Billing\Message\SyncSubscription;
use App\Shared\Contract\Fact;
use App\Task\Contract\TaskAssigned;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * A message goes where its kind says, and a bus takes only its own messages (ADR 0049).
 */
final class MessageRoutingTest extends KernelTestCase
{
    private const string SRC = __DIR__.'/../../../src/';

    /** @return iterable<string, array{class-string}> */
    public static function signalClasses(): iterable
    {
        foreach (glob(self::SRC.'*/Contract/Signal/*.php') ?: [] as $path) {
            /** @var class-string $class */
            $class = 'App\\'.str_replace('/', '\\', substr($path, strlen(self::SRC), -strlen('.php')));

            yield $class => [$class];
        }
    }

    /** @return list<string> */
    private function transportsOf(object $message): array
    {
        /** @var SendersLocatorInterface $senders */
        $senders = static::getContainer()->get('messenger.senders_locator');

        return array_keys(iterator_to_array($senders->getSenders(new Envelope($message))));
    }

    private function bus(string $id): MessageBusInterface
    {
        $bus = static::getContainer()->get($id);
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /** @return iterable<string, array{class-string}> */
    public static function factClasses(): iterable
    {
        foreach (glob(self::SRC.'*/Contract/*.php') ?: [] as $path) {
            /** @var class-string $class */
            $class = 'App\\'.str_replace('/', '\\', substr($path, strlen(self::SRC), -strlen('.php')));

            if (is_subclass_of($class, Fact::class)) {
                yield $class => [$class];
            }
        }
    }

    #[Test]
    public function everyFactShouldBeChecked(): void
    {
        self::assertContains([PasswordResetRequested::class], iterator_to_array(self::factClasses(), preserve_keys: false));
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('factClasses')]
    public function aFactShouldGoToAsyncOnly(string $class): void
    {
        $fact = new \ReflectionClass($class)->newInstanceWithoutConstructor();

        self::assertSame(['async'], $this->transportsOf($fact));
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('signalClasses')]
    public function aSignalShouldGoToAccessSignalsOnly(string $class): void
    {
        $signal = new \ReflectionClass($class)->newInstanceWithoutConstructor();

        self::assertSame(['access_signals'], $this->transportsOf($signal));
    }

    #[Test]
    public function eventBusShouldRefuseAMessageThatIsNeitherAFactNorASignal(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->bus('event.bus')->dispatch(new SyncSubscription('sub_1'));
    }

    #[Test]
    public function billingBusShouldRefuseAFact(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->bus('billing.bus')->dispatch(new TaskAssigned(taskId: Uuid::v7(), workspaceId: Uuid::v7(), assigneeId: 2, actorId: 1));
    }
}
