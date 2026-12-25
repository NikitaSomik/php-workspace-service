<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Repository\AuditLogRepository;
use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Exception\MemberAlreadyExistsException;
use App\Workspace\Service\AddMember;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceMemberControllerTest extends ApiTestCase
{
    private User $user;
    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne();
        $this->colleague = UserFactory::createOne(['email' => 'colleague@example.com']);
        $this->actingAs($this->user);
    }

    private function ownedWorkspace(?WorkspaceRole $colleagueRole = null): Workspace
    {
        return WorkspaceFactory::new()
            ->withMembers(null === $colleagueRole ? [] : [[$this->colleague, $colleagueRole]])
            ->create(['name' => 'Mobile team', 'owner' => $this->user]);
    }

    /** The current user is not the owner here: the colleague is, and the user has the given role. */
    private function workspaceOfTheColleague(WorkspaceRole $userRole): Workspace
    {
        return WorkspaceFactory::new()
            ->withMembers([[$this->user, $userRole]])
            ->create(['name' => 'Mobile team', 'owner' => $this->colleague]);
    }

    private function members(Workspace $workspace): string
    {
        return $this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]);
    }

    private function member(Workspace $workspace, User $user): string
    {
        return $this->route('api_workspace_member_get', ['id' => $workspace->getId()->toRfc4122(), 'userId' => $user->id()]);
    }

    private function leave(Workspace $workspace): string
    {
        return $this->route('api_workspace_leave', ['id' => $workspace->getId()->toRfc4122()]);
    }

    /** @return array<string, string> role by user id */
    private function roles(Response $response): array
    {
        $roles = [];

        foreach ($this->jsonData($response) as $member) {
            $roles[$member['relationships']['user']['data']['id']] = $member['attributes']['role'];
        }

        return $roles;
    }

    /** @return array<int, array{name?: string, email?: string}> what the response tells of each user, by user id */
    private function people(Response $response): array
    {
        $people = [];

        foreach ($this->jsonData($response) as $member) {
            $people[(int) $member['relationships']['user']['data']['id']] = array_intersect_key($member['attributes'], ['name' => true, 'email' => true]);
        }

        return $people;
    }

    /** @return list<string> */
    private function auditMessages(Workspace $workspace): array
    {
        $records = static::getContainer()->get(AuditLogRepository::class)->findForEntity(AuditLogEntityType::WORKSPACE, $workspace->getId()->toRfc4122());

        return array_map(static fn ($record): string => $record->getMessage(), $records);
    }

    #[Test]
    public function getAllShouldListTheMembersToAnyMember(): void
    {
        $workspace = $this->workspaceOfTheColleague(WorkspaceRole::VIEWER);

        $response = $this->get($this->members($workspace));

        self::assertResponseIsSuccessful();
        self::assertSame(
            [(string) $this->colleague->id() => 'owner', (string) $this->user->id() => 'viewer'],
            $this->roles($response),
        );
    }

    #[Test]
    public function getAllShouldShowAnOwnerTheNamesAndEmailsOfTheMembers(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::VIEWER);

        $response = $this->get($this->members($workspace));

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                $this->user->id() => ['name' => $this->user->getName(), 'email' => $this->user->getEmail()],
                $this->colleague->id() => ['name' => $this->colleague->getName(), 'email' => 'colleague@example.com'],
            ],
            $this->people($response),
        );
    }

    #[Test]
    #[TestWith([WorkspaceRole::MEMBER])]
    #[TestWith([WorkspaceRole::VIEWER])]
    public function getAllShouldShowOthersTheNamesAndOnlyTheirOwnEmail(WorkspaceRole $role): void
    {
        $workspace = $this->workspaceOfTheColleague($role);

        $response = $this->get($this->members($workspace));

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                $this->colleague->id() => ['name' => $this->colleague->getName()],
                $this->user->id() => ['name' => $this->user->getName(), 'email' => $this->user->getEmail()],
            ],
            $this->people($response),
        );
    }

    #[Test]
    public function getAllShouldListAMemberWhoseAccountIsGoneWithoutAName(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::MEMBER);
        $colleagueId = $this->colleague->id();
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->delete('users', ['id' => $colleagueId]);

        $response = $this->get($this->members($workspace));

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->people($response)[$colleagueId]);
        self::assertSame('member', $this->roles($response)[$colleagueId]);
    }

    #[Test]
    public function getAllShouldReadThePeopleInOneQueryWhateverTheirNumber(): void
    {
        $workspace = WorkspaceFactory::new()
            ->withMembers(array_map(static fn (User $user): array => [$user, WorkspaceRole::MEMBER], UserFactory::createMany(5)))
            ->create(['owner' => $this->user]);

        $response = $this->withProfiler()->get($this->members($workspace));

        self::assertCount(6, $this->people($response));
        $queriesOnUsers = array_filter($this->executedSql(), static fn (string $sql): bool => str_contains($sql, 'FROM users '));
        self::assertCount(2, $queriesOnUsers, 'One reads the signed-in user, one reads all the members.');
    }

    #[Test]
    public function getAllOfAWorkspaceOfStrangersShouldReturn404(): void
    {
        $this->get($this->members(WorkspaceFactory::createOne()));

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function addShouldMakeARegisteredUserAMember(): void
    {
        $workspace = $this->ownedWorkspace();

        $response = $this->post($this->members($workspace), ['email' => 'Colleague@Example.com']);
        $data = $this->jsonData($response);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', $this->member($workspace, $this->colleague));
        self::assertSame($this->member($workspace, $this->colleague), $data['links']['self']);
        self::assertSame('workspace_members', $data['type']);
        self::assertSame('member', $data['attributes']['role']);
        self::assertSame($this->colleague->getName(), $data['attributes']['name']);
        self::assertSame('colleague@example.com', $data['attributes']['email']);
        self::assertSame(['type' => 'users', 'id' => (string) $this->colleague->id()], $data['relationships']['user']['data']);
        self::assertSame(
            [sprintf('Added user %d to workspace "Mobile team" as member', $this->colleague->id())],
            $this->auditMessages($workspace),
        );
    }

    #[Test]
    public function addWhenNobodyIsRegisteredWithTheEmailShouldReturn422(): void
    {
        $response = $this->post($this->members($this->ownedWorkspace()), ['email' => 'nobody@example.com', 'role' => 'viewer']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('No user is registered with this email.', $this->json($response)['errors'][0]['detail']);
    }

    #[Test]
    public function addOfSomeoneWhoIsAlreadyAMemberShouldReturn409(): void
    {
        $response = $this->post($this->members($this->ownedWorkspace(WorkspaceRole::VIEWER)), ['email' => 'colleague@example.com']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('This user is already a member of the workspace.', $this->json($response)['errors'][0]['detail']);
    }

    #[Test]
    #[TestWith([['email' => 'not-an-email']])]
    #[TestWith([['email' => 'colleague@example.com', 'role' => 'admin']])]
    public function addWithAnInvalidBodyShouldReturn422(array $body): void
    {
        $this->post($this->members($this->ownedWorkspace()), $body);

        self::assertResponseStatusCodeSame(422);
    }

    #[Test]
    #[TestWith([WorkspaceRole::MEMBER])]
    #[TestWith([WorkspaceRole::VIEWER])]
    public function addByAMemberWhoIsNotAnOwnerShouldReturn403(WorkspaceRole $role): void
    {
        UserFactory::createOne(['email' => 'third@example.com']);

        $this->post($this->members($this->workspaceOfTheColleague($role)), ['email' => 'third@example.com']);

        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function changeRoleShouldGiveTheMemberTheNewRole(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::MEMBER);

        $response = $this->put($this->member($workspace, $this->colleague), ['role' => 'owner']);

        self::assertResponseIsSuccessful();
        self::assertSame('owner', $this->jsonAttributes($response)['role']);
        self::assertSame($this->colleague->getName(), $this->jsonAttributes($response)['name']);
        self::assertSame('colleague@example.com', $this->jsonAttributes($response)['email']);
        self::assertSame(
            [sprintf('Changed the role of user %d in workspace "Mobile team" from member to owner', $this->colleague->id())],
            $this->auditMessages($workspace),
        );
    }

    #[Test]
    public function lastOwnerShouldNotBeGivenAnotherRole(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::MEMBER);

        $response = $this->put($this->member($workspace, $this->user), ['role' => 'member']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('A workspace must keep at least one owner.', $this->json($response)['errors'][0]['detail']);
    }

    #[Test]
    public function changeRoleOfSomeoneWhoIsNotAMemberShouldReturn404(): void
    {
        $this->put($this->member($this->ownedWorkspace(), $this->colleague), ['role' => 'viewer']);

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function changeRoleByAMemberWhoIsNotAnOwnerShouldReturn403(): void
    {
        $workspace = $this->workspaceOfTheColleague(WorkspaceRole::MEMBER);

        $this->put($this->member($workspace, $this->user), ['role' => 'owner']);

        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function ownerShouldBeAbleToRemoveAMember(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::MEMBER);

        $this->delete($this->member($workspace, $this->colleague));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([(string) $this->user->id() => 'owner'], $this->roles($this->get($this->members($workspace))));
        self::assertSame(
            [sprintf('Removed user %d from workspace "Mobile team"', $this->colleague->id())],
            $this->auditMessages($workspace),
        );
    }

    #[Test]
    public function getShouldReturnOneMember(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::VIEWER);

        $data = $this->jsonData($this->get($this->member($workspace, $this->colleague)));

        self::assertResponseStatusCodeSame(200);
        self::assertSame('viewer', $data['attributes']['role']);
        self::assertSame($workspace->getMember($this->colleague->id())->getJoinedAt()->format(\DATE_ATOM), $data['attributes']['joined_at']);
        self::assertSame(['type' => 'users', 'id' => (string) $this->colleague->id()], $data['relationships']['user']['data']);
        self::assertSame(['type' => 'workspaces', 'id' => $workspace->getId()->toRfc4122()], $data['relationships']['workspace']['data']);
    }

    #[Test]
    public function getShouldShowAnOwnerTheNameAndEmailOfTheMember(): void
    {
        $attributes = $this->jsonAttributes($this->get($this->member($this->ownedWorkspace(WorkspaceRole::VIEWER), $this->colleague)));

        self::assertSame($this->colleague->getName(), $attributes['name']);
        self::assertSame('colleague@example.com', $attributes['email']);
    }

    #[Test]
    #[TestWith([WorkspaceRole::MEMBER])]
    #[TestWith([WorkspaceRole::VIEWER])]
    public function getShouldShowOthersTheNameWithoutTheEmail(WorkspaceRole $role): void
    {
        $attributes = $this->jsonAttributes($this->get($this->member($this->workspaceOfTheColleague($role), $this->colleague)));

        self::assertSame($this->colleague->getName(), $attributes['name']);
        self::assertArrayNotHasKey('email', $attributes);
    }

    #[Test]
    public function getOfSomeoneWhoIsNotAMemberShouldReturn404(): void
    {
        $this->get($this->member($this->ownedWorkspace(), $this->colleague));

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function memberShouldBeAbleToLeave(): void
    {
        $workspace = $this->workspaceOfTheColleague(WorkspaceRole::VIEWER);

        $this->post($this->leave($workspace));
        self::assertResponseStatusCodeSame(204);
        self::assertSame(
            [sprintf('User %d left workspace "Mobile team"', $this->user->id())],
            $this->auditMessages($workspace),
        );

        $this->get($this->members($workspace));
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function memberWhoIsNotAnOwnerShouldNotRemoveThemselves(): void
    {
        $workspace = $this->workspaceOfTheColleague(WorkspaceRole::MEMBER);

        $this->delete($this->member($workspace, $this->user));

        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function memberWhoIsNotAnOwnerShouldNotRemoveSomeoneElse(): void
    {
        $workspace = $this->workspaceOfTheColleague(WorkspaceRole::MEMBER);

        $this->delete($this->member($workspace, $this->colleague));

        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function lastOwnerShouldNotLeave(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::MEMBER);

        $this->post($this->leave($workspace));

        self::assertResponseStatusCodeSame(409);
    }

    #[Test]
    public function ownerShouldNotRemoveThemselves(): void
    {
        $workspace = $this->ownedWorkspace(WorkspaceRole::OWNER);

        $this->delete($this->member($workspace, $this->user));

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->auditMessages($workspace));
    }

    #[Test]
    public function addOfSomeoneAddedMeanwhileShouldBeRefusedLikeAnExistingMember(): void
    {
        $workspace = $this->ownedWorkspace();
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->insert('workspace_members', [
            'workspace_id' => $workspace->getId()->toRfc4122(),
            'user_id' => $this->colleague->id(),
            'role' => 'viewer',
            'joined_at' => '2026-04-01 10:00:00+00',
        ]);

        $this->expectException(MemberAlreadyExistsException::class);

        static::getContainer()->get(AddMember::class)->handle($workspace, 'colleague@example.com', WorkspaceRole::MEMBER, $this->user->id());
    }
}
