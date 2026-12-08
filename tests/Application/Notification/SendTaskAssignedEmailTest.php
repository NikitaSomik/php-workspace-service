<?php

declare(strict_types=1);

namespace App\Tests\Application\Notification;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Task\TaskFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Task\Entity\Task;
use App\Tests\ApiTestCase;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use PHPUnit\Framework\Attributes\Test;

final class SendTaskAssignedEmailTest extends ApiTestCase
{
    private User $owner;
    private User $colleague;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne(['email' => 'owner@example.com']);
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

    #[Test]
    public function assigneeShouldBeToldByEmailWhichTaskIsTheirs(): void
    {
        $this->assign($this->task(), $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', 'colleague@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'You were assigned "Prepare the release notes"');
        self::assertEmailTextBodyContains($email, 'Prepare the release notes');
        self::assertEmailAddressContains($email, 'From', 'notifications@workspace.test');
    }

    #[Test]
    public function emailShouldNotRevealWhoAssignedTheTask(): void
    {
        $this->assign($this->task(), $this->colleague);

        $this->outbox()->relayEverythingWaiting();
        $this->handleAsTheWorker();

        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertStringNotContainsString('owner@example.com', $email->toString());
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
}
