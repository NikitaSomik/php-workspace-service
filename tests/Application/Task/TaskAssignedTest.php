<?php

declare(strict_types=1);

namespace App\Tests\Application\Task;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Task\TaskFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Task\Contract\TaskAssigned;
use App\Task\Entity\Task;
use App\Task\Enum\TaskStatus;
use App\Tests\ApiTestCase;
use App\Tests\Support\AuditLogFailureToggle;
use App\Tests\Support\FlushCounter;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;

final class TaskAssignedTest extends ApiTestCase
{
    private User $user;
    private User $colleague;
    private User $viewer;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne();
        $this->colleague = UserFactory::createOne();
        $this->viewer = UserFactory::createOne();
        $this->actingAs($this->user);
        $this->workspace = WorkspaceFactory::new()
            ->withMembers([[$this->colleague, WorkspaceRole::MEMBER], [$this->viewer, WorkspaceRole::VIEWER]])
            ->create(['owner' => $this->user]);
    }

    private function task(?User $assignee = null, TaskStatus $status = TaskStatus::TODO): Task
    {
        return TaskFactory::createOne([
            'workspace' => $this->workspace,
            'assigneeId' => $assignee?->id(),
            'status' => $status,
            'cancellationReason' => TaskStatus::CANCELLED === $status ? 'Outdated' : null,
        ]);
    }

    private function assign(Task $task, User $assignee): Response
    {
        return $this->put($this->route('api_task_assign', ['id' => $task->getId()->toRfc4122()]), ['user_id' => $assignee->id()]);
    }

    private function reassign(User $from, User $to): void
    {
        $this->post($this->route('api_workspace_task_reassign', ['id' => $this->workspace->getId()->toRfc4122()]), ['from' => $from->id(), 'to' => $to->id()]);
    }

    private function outbox(): OutboxRelay
    {
        return static::getContainer()->get(OutboxRelay::class);
    }

    /** @return list<TaskAssigned> */
    private function queued(): array
    {
        return array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), self::getQueuedMessages('async')),
            static fn (object $message): bool => $message instanceof TaskAssigned,
        ));
    }

    /**
     * What reaches the queue once worker-outbox has relayed what the request wrote.
     *
     * @return list<TaskAssigned>
     */
    private function published(): array
    {
        $this->outbox()->relayEverythingWaiting();

        return $this->queued();
    }

    #[Test]
    public function assigningShouldAnnounceWhoGotTheTaskAndFromWhom(): void
    {
        $task = $this->task();

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(200);

        self::assertEquals(
            [new TaskAssigned($task->getId(), $this->workspace->getId(), assigneeId: $this->colleague->id(), actorId: $this->user->id())],
            $this->published(),
        );
    }

    #[Test]
    public function assigningSomeoneElseShouldAnnounceTheNewAssignee(): void
    {
        $task = $this->task($this->colleague);

        $this->assign($task, $this->user);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([$this->user->id()], array_map(static fn (TaskAssigned $event): int => $event->assigneeId, $this->published()));
    }

    #[Test]
    public function assigningTheSameAssigneeAgainShouldAnnounceNothing(): void
    {
        $task = $this->task($this->colleague);

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], $this->published());
    }

    #[Test]
    public function refusedAssignmentShouldAnnounceNothing(): void
    {
        $this->assign($this->task(), $this->viewer);
        self::assertResponseStatusCodeSame(422);

        $this->assign($this->task(status: TaskStatus::COMPLETED), $this->colleague);
        self::assertResponseStatusCodeSame(409);

        self::assertSame([], $this->published());
    }

    #[Test]
    public function assignmentThatIsRolledBackShouldAnnounceNothing(): void
    {
        $task = $this->task();
        static::getContainer()->get(AuditLogFailureToggle::class)->enable();

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(500);

        self::assertSame([], $this->published());
    }

    #[Test]
    public function assignmentThatFailsAfterItsFactIsWrittenShouldAnnounceNothing(): void
    {
        $task = $this->task();
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(500);

        self::assertSame(1, $failure->outboxRowsAtFailure());
        self::assertSame(0, $this->outbox()->countWaiting());
        self::assertSame([], $this->published());
    }

    #[Test]
    public function announcementShouldWaitInTheOutboxUntilItIsRelayed(): void
    {
        $task = $this->task();

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], $this->queued());
        self::assertSame(1, $this->outbox()->countWaiting());

        self::assertCount(1, $this->published());
        self::assertSame(0, $this->outbox()->countWaiting());
    }

    #[Test]
    public function takingATaskOffItsAssigneeShouldAnnounceNothing(): void
    {
        $task = $this->task($this->colleague);

        $this->delete($this->route('api_task_unassign', ['id' => $task->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], $this->published());
    }

    #[Test]
    public function handingWorkOverShouldAnnounceEveryTaskThatChangedHands(): void
    {
        $first = $this->task($this->colleague);
        $second = $this->task($this->colleague, TaskStatus::IN_PROGRESS);
        $this->task($this->colleague, TaskStatus::COMPLETED);

        $this->reassign($this->colleague, $this->user);
        self::assertResponseStatusCodeSame(200);

        $published = $this->published();
        $taskIds = array_map(static fn (TaskAssigned $event): string => $event->taskId->toRfc4122(), $published);
        sort($taskIds);
        $expected = [$first->getId()->toRfc4122(), $second->getId()->toRfc4122()];
        sort($expected);
        self::assertSame($expected, $taskIds);
        foreach ($published as $event) {
            self::assertSame($this->user->id(), $event->assigneeId);
            self::assertSame($this->user->id(), $event->actorId);
        }
    }

    #[Test]
    public function handOverThatIsRolledBackShouldAnnounceNothing(): void
    {
        $this->task($this->colleague);
        static::getContainer()->get(AuditLogFailureToggle::class)->enable();

        $this->reassign($this->colleague, $this->user);
        self::assertResponseStatusCodeSame(500);

        self::assertSame([], $this->published());
    }

    #[Test]
    public function handOverThatFailsAfterItsFactsAreWrittenShouldAnnounceNothing(): void
    {
        $this->task($this->colleague);
        $this->task($this->colleague);
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->reassign($this->colleague, $this->user);
        self::assertResponseStatusCodeSame(500);

        self::assertSame(2, $failure->outboxRowsAtFailure());
        self::assertSame(0, $this->outbox()->countWaiting());
        self::assertSame([], $this->published());
    }

    #[Test]
    public function aRequestThatPublishesAFactShouldRecordNothingInTheInbox(): void
    {
        $this->assign($this->task(), $this->colleague);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM messenger_inbox'));
    }

    #[Test]
    public function aFactShouldKeepTheIdItWasWrittenToTheOutboxWithWhenItIsRelayed(): void
    {
        $this->assign($this->task(), $this->colleague);
        self::assertResponseStatusCodeSame(200);

        $waiting = $this->outbox()->waiting();
        self::assertCount(1, $waiting);
        $writtenId = $waiting[0]->last(MessageIdStamp::class)?->getId();
        self::assertIsString($writtenId);

        $this->outbox()->relayEverythingWaiting();
        $relayed = self::getQueuedMessages('async');
        self::assertCount(1, $relayed);
        self::assertSame($writtenId, $relayed[0]->last(MessageIdStamp::class)?->getId());
    }

    #[Test]
    public function publishingAFactShouldNotFlushTheAssignmentBeforeItsTransactionEnds(): void
    {
        $task = $this->task();
        $counter = static::getContainer()->get(FlushCounter::class);
        $flushesBefore = $counter->flushes();

        $this->assign($task, $this->colleague);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(1, $counter->flushes() - $flushesBefore);
    }

    #[Test]
    public function aFactShouldBeCorrelatedWithTheRequestItWasPublishedIn(): void
    {
        $response = $this->assign($this->task(), $this->colleague);
        self::assertResponseStatusCodeSame(200);

        $this->outbox()->relayEverythingWaiting();
        $relayed = self::getQueuedMessages('async');
        self::assertCount(1, $relayed);
        self::assertSame($response->headers->get('X-Request-Id'), $relayed[0]->last(CorrelationStamp::class)?->getId());
    }

    #[Test]
    public function aRequestIdSentByAClientShouldNotBecomeTheCorrelationIdOfAFact(): void
    {
        $response = $this->withHeader('X-Request-Id', 'chosen-by-client')->assign($this->task(), $this->colleague);
        self::assertResponseStatusCodeSame(200);

        $this->outbox()->relayEverythingWaiting();
        $relayed = self::getQueuedMessages('async');
        self::assertCount(1, $relayed);
        $correlationId = $relayed[0]->last(CorrelationStamp::class)?->getId();
        self::assertNotSame('chosen-by-client', $correlationId);
        self::assertSame($response->headers->get('X-Request-Id'), $correlationId);
    }
}
