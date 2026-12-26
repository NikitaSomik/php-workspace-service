<?php

declare(strict_types=1);

namespace App\Tests\Application\Logging;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Task\TaskFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\MailFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Enum\WorkspaceRole;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;

final class WorkerLoggingTest extends ApiTestCase
{
    private User $owner;
    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne();
        $this->colleague = UserFactory::createOne();
        $this->actingAs($this->owner);
    }

    /**
     * Assigns a task over HTTP and relays the fact, as worker-outbox does.
     *
     * @return array{string, string} the id of the relayed message and the request id returned to the client
     */
    private function relayedAssignment(): array
    {
        $workspace = WorkspaceFactory::new()->withMembers([[$this->colleague, WorkspaceRole::MEMBER]])->create(['owner' => $this->owner]);
        $task = TaskFactory::createOne(['workspace' => $workspace]);

        $response = $this->put($this->route('api_task_assign', ['id' => $task->getId()->toRfc4122()]), ['user_id' => $this->colleague->id()]);
        self::assertResponseStatusCodeSame(200);
        $requestId = $response->headers->get('X-Request-Id');
        self::assertIsString($requestId);

        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
        $queued = self::getQueuedMessages('async');
        self::assertCount(1, $queued);
        $messageId = $queued[0]->last(MessageIdStamp::class)?->getId();
        self::assertIsString($messageId);

        return [$messageId, $requestId];
    }

    private function logs(): TestHandler
    {
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');

        return $logs;
    }

    private function writeMarker(): void
    {
        static::getContainer()->get(LoggerInterface::class)->info('Marker after the worker');
    }

    private function marker(): LogRecord
    {
        $markers = array_values(array_filter($this->logs()->getRecords(), static fn (LogRecord $record): bool => 'Marker after the worker' === $record->message));
        self::assertCount(1, $markers);

        return $markers[0];
    }

    private static function assertCarriesTheIds(LogRecord $record, string $messageId, string $correlationId): void
    {
        self::assertSame($messageId, $record->extra['message_id'] ?? null, $record->message);
        self::assertSame($correlationId, $record->extra['correlation_id'] ?? null, $record->message);
    }

    #[Test]
    public function everyRecordWrittenWhileTheWorkerHandlesAFactShouldCarryItsIdAndTheRequestId(): void
    {
        [$messageId, $requestId] = $this->relayedAssignment();
        $this->logs()->clear();

        self::consumeQueuedMessages('async');

        self::assertEmailCount(1);
        $records = $this->logs()->getRecords();
        self::assertNotEmpty($records);
        foreach ($records as $record) {
            self::assertCarriesTheIds($record, $messageId, $requestId);
        }
    }

    #[Test]
    public function aRecordWrittenOnceTheWorkerTurnedFromTheMessageShouldCarryNeitherId(): void
    {
        $this->relayedAssignment();
        $this->logs()->clear();

        self::consumeQueuedMessages('async');
        $this->writeMarker();

        $marker = $this->marker();
        self::assertArrayNotHasKey('message_id', $marker->extra);
        self::assertArrayNotHasKey('correlation_id', $marker->extra);
    }

    #[Test]
    public function theRetriesAndTheFailureOfAFactShouldBeLoggedWithItsIdAndTheRequestId(): void
    {
        [$messageId, $requestId] = $this->relayedAssignment();
        $this->logs()->clear();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(4);

        try {
            self::consumeQueuedMessages('async');
            self::fail('The fact should fail once its retries are spent.');
        } catch (HandlerFailedException) {
        }
        $records = $this->logs()->getRecords();
        $this->writeMarker();

        $retries = array_filter($records, static fn (LogRecord $record): bool => Level::Warning === $record->level && str_contains($record->message, 'Sending for retry'));
        $toFailureTransport = array_filter($records, static fn (LogRecord $record): bool => str_contains($record->message, 'will be sent to the failure transport'));
        self::assertCount(3, $retries);
        self::assertCount(1, $toFailureTransport);
        foreach ($records as $record) {
            self::assertCarriesTheIds($record, $messageId, $requestId);
        }
        self::assertArrayNotHasKey('message_id', $this->marker()->extra);
    }

    #[Test]
    #[TestWith(['colleague@example.com'])]
    #[TestWith(["o'brien@example.com"])]
    public function theMailServersReplyShouldBeLoggedWithoutTheAddressItNames(string $address): void
    {
        $this->colleague = UserFactory::createOne(['email' => $address]);
        $this->relayedAssignment();
        $this->logs()->clear();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(4, sprintf(
            'Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <%s>: Recipient address rejected".',
            $address,
        ));

        try {
            self::consumeQueuedMessages('async');
            self::fail('The fact should fail once its retries are spent.');
        } catch (HandlerFailedException) {
        }

        $formatter = new JsonFormatter(includeStacktraces: true);
        // Production does not log the parameters of SQL statements.
        $records = array_filter($this->logs()->getRecords(), static fn (LogRecord $record): bool => 'doctrine' !== $record->channel);
        $written = implode("\n", array_map(static fn (LogRecord $record): string => $formatter->format($record), $records));
        self::assertStringContainsString('550 5.1.1 <[address]>: Recipient address rejected', $written);
        self::assertStringContainsString('"code":550', $written);
        self::assertStringNotContainsString($address, $written);
    }

    #[Test]
    public function aFactReceivedWithoutItsIdsShouldBeLoggedWithNeither(): void
    {
        $this->relayedAssignment();
        $queue = self::getMessengerTransport('async');
        $relayed = self::getQueuedMessages('async')[0];
        $queue->reset();
        $queue->send($relayed->withoutAll(MessageIdStamp::class)->withoutAll(CorrelationStamp::class));
        $this->logs()->clear();

        self::consumeQueuedMessages('async');

        self::assertEmailCount(1);
        $records = $this->logs()->getRecords();
        self::assertNotEmpty($records);
        foreach ($records as $record) {
            self::assertArrayNotHasKey('message_id', $record->extra, $record->message);
            self::assertArrayNotHasKey('correlation_id', $record->extra, $record->message);
        }
    }
}
