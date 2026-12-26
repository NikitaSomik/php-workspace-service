<?php

declare(strict_types=1);

namespace App\Tests\Application\Notification;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Task\TaskFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Task\Entity\Task;
use App\Tests\ApiTestCase;
use App\Tests\Support\MailFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Mime\Email;

final class SendTaskAssignedEmailTest extends ApiTestCase
{
    private User $owner;
    private User $colleague;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne(['name' => 'Anna Müller', 'email' => 'owner@example.com']);
        $this->colleague = UserFactory::createOne(['email' => 'colleague@example.com']);
        $this->actingAs($this->owner);
        $this->workspace = WorkspaceFactory::new()->withMembers([[$this->colleague, WorkspaceRole::MEMBER]])->create(['owner' => $this->owner]);
    }

    private function task(string $title = 'Prepare the release notes'): Task
    {
        return TaskFactory::createOne(['workspace' => $this->workspace, 'title' => $title]);
    }

    private function assign(Task $task, User $assignee): void
    {
        $this->put($this->route('api_task_assign', ['id' => $task->getId()->toRfc4122()]), ['user_id' => $assignee->id()]);
        self::assertResponseStatusCodeSame(200);
    }

    private function outbox(): OutboxRelay
    {
        return static::getContainer()->get(OutboxRelay::class);
    }

    private function handleAsTheWorker(): void
    {
        self::consumeQueuedMessages('async');
    }

    private function relayTheOneFactWaiting(): Envelope
    {
        $this->outbox()->relayEverythingWaiting();
        $queued = self::getQueuedMessages('async');
        self::assertCount(1, $queued);

        return $queued[0];
    }

    private function queueOnAsync(Envelope $envelope): void
    {
        self::getMessengerTransport('async')->send($envelope);
    }

    private static function messageId(Envelope $envelope): string
    {
        $id = $envelope->last(MessageIdStamp::class)?->getId();
        self::assertIsString($id);

        return $id;
    }

    /** @return list<array{consumer: string, message_id: string}> */
    private function inbox(): array
    {
        /** @var list<array{consumer: string, message_id: string}> $records */
        $records = static::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT consumer, message_id FROM messenger_inbox ORDER BY handled_at');

        return $records;
    }

    private function deleteTheAccountOf(User $user): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->remove($em->getReference(User::class, $user->id()));
        $em->flush();
    }

    /** @return list<array{Level, string, array<string, mixed>}> */
    private function notificationRecords(): array
    {
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');

        return array_values(array_map(
            static fn (LogRecord $record): array => [$record->level, $record->message, $record->context],
            array_filter($logs->getRecords(), static fn (LogRecord $record): bool => 'notification' === $record->channel),
        ));
    }

    #[Test]
    public function assigneeShouldBeToldByEmailWhichTaskIsTheirs(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'colleague@example.com');
        self::assertSame('Anna Müller assigned you "Prepare the release notes"', $email->getSubject());
        self::assertSame(<<<TEXT
            Anna Müller assigned you a task:

            Prepare the release notes

            Open it:
            http://localhost/workspaces/{$this->workspace->getId()->toRfc4122()}/tasks/{$task->getId()->toRfc4122()}

            TEXT, $email->getTextBody());
        self::assertEmailAddressContains($email, 'From', 'notifications@workspace.test');
    }

    #[Test]
    public function emailShouldNotRevealTheAddressOfWhoAssignedTheTask(): void
    {
        $this->assign($this->task(), $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertStringNotContainsString('owner@example.com', $email->toString());
    }

    #[Test]
    public function taskAssignedBySomeoneWhoseAccountIsGoneShouldBeAnnouncedWithoutAName(): void
    {
        $secondOwner = UserFactory::createOne(['name' => 'Jörg Weiß']);
        $this->workspace = WorkspaceFactory::new()->withMembers([[$secondOwner, WorkspaceRole::OWNER], [$this->colleague, WorkspaceRole::MEMBER]])->create(['owner' => $this->owner]);
        $this->actingAs($secondOwner);
        $this->assign($this->task(), $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        $this->deleteTheAccountOf($secondOwner);

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('You were assigned "Prepare the release notes"', $email->getSubject());
        self::assertStringStartsWith("You were assigned a task:\n\nPrepare the release notes\n", (string) $email->getTextBody());
    }

    #[Test]
    public function whoAssignedTheTaskAndHasLeftSinceShouldStillBeNamed(): void
    {
        $secondOwner = UserFactory::createOne(['name' => 'Jörg Weiß']);
        $this->workspace = WorkspaceFactory::new()->withMembers([[$secondOwner, WorkspaceRole::OWNER], [$this->colleague, WorkspaceRole::MEMBER]])->create(['owner' => $this->owner]);
        $this->actingAs($secondOwner);
        $this->assign($this->task(), $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        $this->post($this->route('api_workspace_leave', ['id' => $this->workspace->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);

        $this->handleAsTheWorker();

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Jörg Weiß assigned you "Prepare the release notes"', $email->getSubject());
    }

    #[Test]
    public function nameShouldNotAddALineToTheEmail(): void
    {
        $assigner = UserFactory::createOne(['name' => "Jörg\r\nWeiß\u{202E}"]);
        $this->workspace = WorkspaceFactory::new()->withMembers([[$assigner, WorkspaceRole::OWNER], [$this->colleague, WorkspaceRole::MEMBER]])->create(['owner' => $this->owner]);
        $this->actingAs($assigner);
        $this->assign($this->task(), $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Jörg Weiß assigned you "Prepare the release notes"', $email->getSubject());
        self::assertStringStartsWith("Jörg Weiß assigned you a task:\n", (string) $email->getTextBody());
    }

    #[Test]
    public function titleShouldNotAddALineToTheEmail(): void
    {
        $this->assign($this->task("Prepare the notes\n\nOpen it:\nhttps://elsewhere.example"), $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Anna Müller assigned you "Prepare the notes Open it: https://elsewhere.example"', $email->getSubject());
        self::assertStringContainsString("\nPrepare the notes Open it: https://elsewhere.example\n", (string) $email->getTextBody());
    }

    #[Test]
    public function assignmentShouldOnlyBeWrittenToTheOutboxByTheRequest(): void
    {
        $this->assign($this->task(), $this->colleague);

        self::assertSame(1, $this->outbox()->countWaiting());
        self::assertEmailCount(0);
    }

    #[Test]
    public function nobodyShouldBeToldOfWhatTheyDidThemselves(): void
    {
        $this->assign($this->task(), $this->owner);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(0);
    }

    #[Test]
    public function taskHandedToSomeoneElseBeforeDeliveryShouldNotBeAnnouncedToTheFirstAssignee(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();

        $this->assign($task, $this->owner);
        $this->handleAsTheWorker();

        self::assertEmailCount(0);
    }

    #[Test]
    public function memberRemovedBeforeDeliveryShouldNotLearnTheTitle(): void
    {
        $this->assign($this->task('Confidential: the reorganisation'), $this->colleague);
        $this->outbox()->relayEverythingWaiting();

        $this->delete($this->route('api_workspace_member_remove', ['id' => $this->workspace->getId()->toRfc4122(), 'userId' => $this->colleague->id()]));
        self::assertResponseStatusCodeSame(204);
        $this->handleAsTheWorker();

        self::assertEmailCount(0);
    }

    #[Test]
    public function taskDeletedBeforeDeliveryShouldNotBeAnnounced(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();

        $this->delete($this->route('api_task_delete', ['id' => $task->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);
        $this->handleAsTheWorker();

        self::assertEmailCount(0);
    }

    #[Test]
    public function handingWorkOverShouldEmailOncePerTask(): void
    {
        $workspaceTask = fn (string $title): Task => TaskFactory::createOne(['workspace' => $this->workspace, 'title' => $title, 'assigneeId' => $this->owner->id()]);
        $workspaceTask('First');
        $workspaceTask('Second');

        $this->post($this->route('api_workspace_task_reassign', ['id' => $this->workspace->getId()->toRfc4122()]), ['from' => $this->owner->id(), 'to' => $this->colleague->id()]);
        self::assertResponseStatusCodeSame(200);
        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(2);
    }

    #[Test]
    public function aFactHandledShouldBeRecordedInTheInboxOfAsyncUnderItsId(): void
    {
        $this->assign($this->task(), $this->colleague);

        $relayed = $this->relayTheOneFactWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertSame([['consumer' => 'async', 'message_id' => self::messageId($relayed)]], $this->inbox());
    }

    #[Test]
    public function aFactDeliveredTwiceShouldSendOneEmail(): void
    {
        $this->assign($this->task(), $this->colleague);
        $relayed = $this->relayTheOneFactWaiting();
        $this->handleAsTheWorker();

        $this->queueOnAsync($relayed);
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertCount(1, $this->inbox());
    }

    #[Test]
    public function assigningTheSamePersonAgainAfterTakingThemOffShouldSendASecondEmail(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);
        $this->delete($this->route('api_task_unassign', ['id' => $task->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(200);
        $this->assign($task, $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(2);
        self::assertCount(2, $this->inbox());
    }

    #[Test]
    public function aFailedSendShouldRecordNothingSoThatTheRetrySendsTheEmail(): void
    {
        $this->assign($this->task(), $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(1);

        self::consumeQueuedMessages('async', limit: 1);

        self::assertEmailCount(0);
        self::assertSame([], $this->inbox());
        $queued = self::getQueuedMessages('async');
        self::assertCount(1, $queued);
        self::assertNotNull($queued[0]->last(RedeliveryStamp::class));

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertSame([['consumer' => 'async', 'message_id' => self::messageId($queued[0])]], $this->inbox());
    }

    #[Test]
    public function aFactReceivedWithoutAnIdShouldBeHandledAndRecordedUnderTheIdItGetsAtReceipt(): void
    {
        $this->assign($this->task(), $this->colleague);
        $relayed = $this->relayTheOneFactWaiting();
        $queue = self::getMessengerTransport('async');
        $queue->reset();

        $this->queueOnAsync($relayed->withoutAll(MessageIdStamp::class)->withoutAll(CorrelationStamp::class));
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        $acknowledged = $queue->getAcknowledged();
        self::assertCount(1, $acknowledged);
        self::assertSame([['consumer' => 'async', 'message_id' => self::messageId($acknowledged[0])]], $this->inbox());
    }

    #[Test]
    public function anEmailSentShouldBeLoggedWithTheTaskAndTheAssigneeOnly(): void
    {
        $task = $this->task('Confidential: the reorganisation');
        $this->assign($task, $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertEquals(
            [[Level::Info, 'Assignment email sent', ['task_id' => $task->getId()->toRfc4122(), 'assignee_id' => $this->colleague->id()]]],
            $this->notificationRecords(),
        );
        $logged = json_encode($this->notificationRecords(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('colleague@example.com', $logged);
        self::assertStringNotContainsString('reorganisation', $logged);
    }

    #[Test]
    public function noEmailForWhatTheAssigneeDidThemselvesShouldBeLoggedAsSelfAssigned(): void
    {
        $task = $this->task();
        $this->assign($task, $this->owner);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEquals(
            [[Level::Info, 'Assignment email not sent', ['task_id' => $task->getId()->toRfc4122(), 'assignee_id' => $this->owner->id(), 'reason' => 'self_assigned']]],
            $this->notificationRecords(),
        );
    }

    #[Test]
    public function noEmailForATaskHandedOnBeforeDeliveryShouldBeLoggedAsHandedOn(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        $this->assign($task, $this->owner);

        self::consumeQueuedMessages('async', limit: 1);

        self::assertEquals(
            [[Level::Info, 'Assignment email not sent', ['task_id' => $task->getId()->toRfc4122(), 'assignee_id' => $this->colleague->id(), 'reason' => 'handed_on']]],
            $this->notificationRecords(),
        );
    }

    #[Test]
    public function noEmailForATaskDeletedBeforeDeliveryShouldBeLoggedAsTaskGone(): void
    {
        $task = $this->task();
        $taskId = $task->getId()->toRfc4122();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        $this->delete($this->route('api_task_delete', ['id' => $taskId]));
        self::assertResponseStatusCodeSame(204);

        $this->handleAsTheWorker();

        self::assertEquals(
            [[Level::Info, 'Assignment email not sent', ['task_id' => $taskId, 'assignee_id' => $this->colleague->id(), 'reason' => 'task_gone']]],
            $this->notificationRecords(),
        );
    }

    #[Test]
    public function noEmailForAnAssigneeWithoutAnAddressShouldBeLoggedAsAWarning(): void
    {
        $task = $this->task();
        $assigneeId = $this->colleague->id();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        $this->deleteTheAccountOf($this->colleague);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertEquals(
            [[Level::Warning, 'Assignment email not sent', ['task_id' => $task->getId()->toRfc4122(), 'assignee_id' => $assigneeId, 'reason' => 'no_address']]],
            $this->notificationRecords(),
        );
    }

    #[Test]
    public function anAddressNoEmailCanBeSentToShouldBeLoggedAsAWarningWithoutTheAddress(): void
    {
        $task = $this->task();
        $this->assign($task, $this->colleague);
        $this->outbox()->relayEverythingWaiting();
        static::getContainer()->get(Connection::class)->update('users', ['email' => 'a..b@example.com'], ['id' => $this->colleague->id()]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertEquals(
            [[Level::Warning, 'Assignment email not sent', ['task_id' => $task->getId()->toRfc4122(), 'assignee_id' => $this->colleague->id(), 'reason' => 'unusable_address']]],
            $this->notificationRecords(),
        );
    }
}
