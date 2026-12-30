<?php

declare(strict_types=1);

namespace App\Tests\Application\Task;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Task\TaskFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Task\Enum\TaskStatus;
use App\Task\ValueObject\TaskOrigin;
use App\Tests\ApiTestCase;
use App\Workspace\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Uid\Uuid;

final class TaskOriginTest extends ApiTestCase
{
    private const string MEETING = '019b0c5e-7d1c-7c3e-9d59-0a4d5f1b2c3d';
    private const string OTHER_MEETING = '019b0c5e-7d1c-7c3e-9d59-0a4d5f1b2c3e';
    private const array ORIGIN = ['meeting_id' => self::MEETING, 'user_id' => 8, 'said_at' => '2026-12-01T10:00:03.320+00:00'];

    private User $user;
    private Workspace $workspace;
    private string $tasks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne();
        $this->actingAs($this->user);
        $this->workspace = WorkspaceFactory::createOne(['owner' => $this->user]);
        $this->tasks = $this->route('api_workspace_task_get_all', ['id' => $this->workspace->getId()->toRfc4122()]);
    }

    private function taskSaidIn(string $meetingId, string $title, TaskStatus $status = TaskStatus::TODO, ?Workspace $workspace = null): void
    {
        TaskFactory::createOne([
            'workspace' => $workspace ?? $this->workspace,
            'title' => $title,
            'status' => $status,
            'origin' => new TaskOrigin(Uuid::fromString($meetingId), userId: 8, saidAt: new \DateTimeImmutable('2026-12-01T10:00:03.320Z')),
        ]);
    }

    /** @return list<string> */
    private function titles(string $query): array
    {
        $response = $this->get($this->tasks.$query);
        self::assertResponseIsSuccessful();

        $titles = array_map(static fn (array $task): string => $task['attributes']['title'], $this->jsonData($response));
        sort($titles);

        return $titles;
    }

    #[Test]
    public function createWithAnOriginShouldKeepItToTheMillisecond(): void
    {
        $created = $this->jsonData($this->post($this->tasks, ['title' => 'Fix the login', 'origin' => self::ORIGIN]));
        self::assertResponseStatusCodeSame(201);
        self::assertSame(self::ORIGIN, $created['attributes']['origin']);

        static::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(self::ORIGIN, $this->jsonAttributes($this->get($this->route('api_task_get', ['id' => $created['id']])))['origin']);
    }

    #[Test]
    #[TestWith(['2026-12-01T12:00:03.320+02:00', '2026-12-01T10:00:03.320+00:00'])]
    #[TestWith(['2026-12-01T10:00:03.320Z', '2026-12-01T10:00:03.320+00:00'])]
    #[TestWith(['2026-12-01T10:00:03.5Z', '2026-12-01T10:00:03.500+00:00'])]
    #[TestWith(['2026-12-01T10:00:03Z', '2026-12-01T10:00:03.000+00:00'])]
    #[TestWith(['2026-12-31T10:00:03Z', '2026-12-31T10:00:03.000+00:00'])]
    #[TestWith(['2028-02-29T10:00:03Z', '2028-02-29T10:00:03.000+00:00'])]
    public function theMomentOfAnOriginShouldBeAnsweredInUtc(string $sent, string $answered): void
    {
        $created = $this->jsonData($this->post($this->tasks, ['title' => 'Fix the login', 'origin' => ['said_at' => $sent] + self::ORIGIN]));
        self::assertSame($answered, $created['attributes']['origin']['said_at']);

        static::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame($answered, $this->jsonAttributes($this->get($this->route('api_task_get', ['id' => $created['id']])))['origin']['said_at']);
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2147483647])]
    public function createShouldAcceptAnyIdAUserCanHave(int $userId): void
    {
        $attributes = $this->jsonAttributes($this->post($this->tasks, ['title' => 'Fix the login', 'origin' => ['user_id' => $userId] + self::ORIGIN]));

        self::assertResponseStatusCodeSame(201);
        self::assertSame($userId, $attributes['origin']['user_id']);
    }

    #[Test]
    public function createWithoutAnOriginShouldAnswerNull(): void
    {
        $attributes = $this->jsonAttributes($this->post($this->tasks, ['title' => 'Fix the login']));

        self::assertResponseStatusCodeSame(201);
        self::assertArrayHasKey('origin', $attributes);
        self::assertNull($attributes['origin']);
    }

    #[Test]
    public function createWithANullOriginShouldAnswerNull(): void
    {
        $attributes = $this->jsonAttributes($this->post($this->tasks, ['title' => 'Fix the login', 'origin' => null]));

        self::assertResponseStatusCodeSame(201);
        self::assertNull($attributes['origin']);
    }

    /** @param array<string, mixed> $wrong */
    #[Test]
    #[TestWith([['meeting_id' => 'abc'], '/origin/meeting_id'])]
    #[TestWith([['meeting_id' => ''], '/origin/meeting_id'])]
    #[TestWith([['meeting_id' => null], '/origin/meeting_id'])]
    #[TestWith([['user_id' => 0], '/origin/user_id'])]
    #[TestWith([['user_id' => -1], '/origin/user_id'])]
    #[TestWith([['user_id' => 2147483648], '/origin/user_id'])]
    #[TestWith([['user_id' => '8'], '/origin/user_id'])]
    #[TestWith([['said_at' => ''], '/origin/said_at'])]
    #[TestWith([['said_at' => 'yesterday'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01T10:00:03.320'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01T10:00:03.3201Z'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-02-29T10:00:03Z'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-02-30T10:00:03Z'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01T25:00:03Z'], '/origin/said_at'])]
    #[TestWith([['said_at' => '1999-12-31T23:59:59Z'], '/origin/said_at'])]
    #[TestWith([['said_at' => '9999-12-31T23:59:59-01:00'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01T10:00:03 Europe/Kyiv'], '/origin/said_at'])]
    #[TestWith([['said_at' => '2026-12-01T10:00:03+99:00'], '/origin/said_at'])]
    #[TestWith([['said_at' => "2026-12-01T10:00:03Z\n"], '/origin/said_at'])]
    public function createWhenAFieldOfTheOriginIsInvalidShouldReturn422(array $wrong, string $pointer): void
    {
        $response = $this->post($this->tasks, ['title' => 'Fix the login', 'origin' => $wrong + self::ORIGIN]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pointer], $this->errorPointers($response));
        self::assertSame([], $this->titles(''));
    }

    #[Test]
    #[TestWith(['meeting_id'])]
    #[TestWith(['user_id'])]
    #[TestWith(['said_at'])]
    public function createWhenTheOriginIsIncompleteShouldReturn422(string $missing): void
    {
        $response = $this->post($this->tasks, ['title' => 'Fix the login', 'origin' => array_diff_key(self::ORIGIN, [$missing => true])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/origin/'.$missing], $this->errorPointers($response));
    }

    #[Test]
    public function createWhenTheOriginIsNotAnObjectShouldReturn422(): void
    {
        $response = $this->post($this->tasks, ['title' => 'Fix the login', 'origin' => self::MEETING]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/origin'], $this->errorPointers($response));
    }

    #[Test]
    public function updateShouldLeaveTheOriginAlone(): void
    {
        $id = $this->jsonData($this->post($this->tasks, ['title' => 'Fix the login', 'origin' => self::ORIGIN]))['id'];

        $response = $this->put($this->route('api_task_update', ['id' => $id]), [
            'title' => 'Fix the sign-in',
            'origin' => ['meeting_id' => self::OTHER_MEETING] + self::ORIGIN,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('Fix the sign-in', $this->jsonAttributes($response)['title']);
        self::assertSame(self::ORIGIN, $this->jsonAttributes($response)['origin']);
    }

    #[Test]
    public function getAllWhenFilteredByMeetingShouldReturnOnlyItsTasks(): void
    {
        $this->taskSaidIn(self::MEETING, 'First');
        $this->taskSaidIn(self::MEETING, 'Second');
        $this->taskSaidIn(self::OTHER_MEETING, 'Of another meeting');
        TaskFactory::createOne(['workspace' => $this->workspace, 'title' => 'Of no meeting']);

        self::assertSame(['First', 'Second'], $this->titles('?filter[meeting]='.self::MEETING));
        self::assertSame(2, $this->json($this->get($this->tasks.'?page[size]=1&filter[meeting]='.self::MEETING))['meta']['page']['total']);
    }

    #[Test]
    public function getAllWhenFilteredByMeetingShouldLeaveOutTheTasksOfAnotherWorkspace(): void
    {
        $this->taskSaidIn(self::MEETING, 'Here');
        $this->taskSaidIn(self::MEETING, 'Elsewhere', workspace: WorkspaceFactory::createOne(['owner' => $this->user]));

        self::assertSame(['Here'], $this->titles('?filter[meeting]='.self::MEETING));
    }

    #[Test]
    public function getAllShouldCombineTheMeetingWithOtherFilters(): void
    {
        $this->taskSaidIn(self::MEETING, 'Open');
        $this->taskSaidIn(self::MEETING, 'Done', TaskStatus::COMPLETED);

        self::assertSame(['Done'], $this->titles('?filter[status]=completed&filter[meeting]='.self::MEETING));
    }

    #[Test]
    public function getAllWhenNoTaskComesFromTheMeetingShouldReturnNoTask(): void
    {
        TaskFactory::createOne(['workspace' => $this->workspace]);

        self::assertSame([], $this->titles('?filter[meeting]='.self::MEETING));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['abc'])]
    #[TestWith(['1'])]
    #[TestWith([self::MEETING.'%0A'])]
    public function getAllWhenTheMeetingIsInvalidShouldReturn422(string $meeting): void
    {
        $response = $this->get($this->tasks.'?filter[meeting]='.$meeting);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['parameter' => 'filter[meeting]'], $this->json($response)['errors'][0]['source']);
    }
}
