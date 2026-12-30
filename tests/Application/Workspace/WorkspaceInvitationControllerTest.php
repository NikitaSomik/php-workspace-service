<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\AuditLog\Entity\AuditLog;
use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Repository\AuditLogRepository;
use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\InvitationFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class WorkspaceInvitationControllerTest extends ApiTestCase
{
    private User $user;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne(['name' => 'Anna Müller']);
        $this->workspace = WorkspaceFactory::createOne(['name' => 'Mobile team', 'owner' => $this->user]);
        $this->actingAs($this->user);
    }

    private function invitations(Workspace $workspace): string
    {
        return $this->route('api_workspace_invitation_get_all', ['id' => $workspace->getId()->toRfc4122()]);
    }

    private function invitation(Workspace $workspace, string $invitationId): string
    {
        return $this->route('api_workspace_invitation_cancel', ['id' => $workspace->getId()->toRfc4122(), 'invitationId' => $invitationId]);
    }

    private function workspaceWithTheUserAs(WorkspaceRole $role): Workspace
    {
        return WorkspaceFactory::new()->withMembers([[$this->user, $role]])->create();
    }

    /** @return list<array{string, string}> email and status, in the order of the response */
    private function emailsAndStatuses(Response $response): array
    {
        return array_map(
            static fn (array $invitation): array => [$invitation['attributes']['email'], $invitation['attributes']['status']],
            $this->jsonData($response),
        );
    }

    /** @return list<AuditLog> */
    private function auditRecords(): array
    {
        return static::getContainer()->get(AuditLogRepository::class)->findForEntity(AuditLogEntityType::WORKSPACE, $this->workspace->getId()->toRfc4122());
    }

    #[Test]
    public function inviteShouldCreateAWaitingInvitation(): void
    {
        $response = $this->post($this->invitations($this->workspace), ['email' => 'New@Example.com', 'role' => 'viewer']);
        $data = $this->jsonData($response);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', $this->invitations($this->workspace));
        self::assertSame('workspace_invitations', $data['type']);
        self::assertSame('new@example.com', $data['attributes']['email']);
        self::assertSame('viewer', $data['attributes']['role']);
        self::assertSame('waiting', $data['attributes']['status']);
        self::assertSame('Anna Müller', $data['attributes']['inviter_name']);
        self::assertEquals(
            new \DateTimeImmutable($data['attributes']['created_at'])->modify('+7 days'),
            new \DateTimeImmutable($data['attributes']['expires_at']),
        );
        self::assertSame(['type' => 'users', 'id' => (string) $this->user->id()], $data['relationships']['inviter']['data']);
        self::assertSame(['type' => 'workspaces', 'id' => $this->workspace->getId()->toRfc4122()], $data['relationships']['workspace']['data']);
    }

    #[Test]
    public function inviteShouldAnswerTheSameForARegisteredEmailAndAnUnknownOne(): void
    {
        WorkspaceFactory::createOne(['owner' => UserFactory::createOne(['email' => 'registered@example.com'])]);

        $registered = $this->post($this->invitations($this->workspace), ['email' => 'registered@example.com', 'role' => 'member']);
        self::assertResponseStatusCodeSame(201);
        $unknown = $this->post($this->invitations($this->workspace), ['email' => 'unknown@example.com', 'role' => 'member']);
        self::assertResponseStatusCodeSame(201);

        $own = ['email' => true, 'created_at' => true, 'expires_at' => true];
        self::assertSame(
            array_diff_key($this->jsonAttributes($unknown), $own),
            array_diff_key($this->jsonAttributes($registered), $own),
        );
        self::assertSame(array_keys($this->jsonAttributes($unknown)), array_keys($this->jsonAttributes($registered)));
    }

    #[Test]
    public function inviteOfAMemberShouldReturn409(): void
    {
        $colleague = UserFactory::createOne(['email' => 'member@example.com']);
        $workspace = WorkspaceFactory::new()->withMembers([[$colleague, WorkspaceRole::VIEWER]])->create(['owner' => $this->user]);

        $response = $this->post($this->invitations($workspace), ['email' => 'Member@Example.com', 'role' => 'member']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(
            [['status' => '409', 'detail' => 'This user is already a member of the workspace.', 'code' => 'already_member', 'title' => 'Already a member']],
            $this->json($response)['errors'],
        );
    }

    #[Test]
    public function inviteOfAnEmailThatAlreadyWaitsShouldReturn409(): void
    {
        InvitationFactory::createOne(['workspace' => $this->workspace, 'email' => 'new@example.com']);

        $response = $this->post($this->invitations($this->workspace), ['email' => 'NEW@example.com', 'role' => 'member']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame(
            [['status' => '409', 'detail' => 'This email already has an invitation to the workspace.', 'code' => 'already_invited', 'title' => 'Already invited']],
            $this->json($response)['errors'],
        );
    }

    #[Test]
    public function inviteOfAnEmailThatWaitsInAnotherWorkspaceShouldReturn201(): void
    {
        InvitationFactory::createOne(['email' => 'new@example.com']);

        $this->post($this->invitations($this->workspace), ['email' => 'new@example.com', 'role' => 'member']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function inviteOfAnEmailWhoseInvitationExpiredShouldEndItAndCreateANewOne(): void
    {
        InvitationFactory::new()->expired()->create(['workspace' => $this->workspace, 'email' => 'new@example.com']);

        $this->post($this->invitations($this->workspace), ['email' => 'new@example.com', 'role' => 'member']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(
            ['expired', 'waiting'],
            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
                'SELECT status FROM workspace_invitations WHERE email = ? ORDER BY created_at',
                ['new@example.com'],
            ),
        );
    }

    #[Test]
    public function inviteOfAnEmailWhoseInvitationWasCancelledShouldReturn201(): void
    {
        $id = $this->jsonData($this->post($this->invitations($this->workspace), ['email' => 'new@example.com', 'role' => 'member']))['id'];
        $this->delete($this->invitation($this->workspace, $id));

        $this->post($this->invitations($this->workspace), ['email' => 'new@example.com', 'role' => 'member']);

        self::assertResponseStatusCodeSame(201);
    }

    /** @param array<string, string> $body */
    #[Test]
    #[TestWith([['email' => 'not-an-email', 'role' => 'member'], '/email'])]
    #[TestWith([['email' => 'a..b@example.com', 'role' => 'member'], '/email'])]
    #[TestWith([['email' => '', 'role' => 'member'], '/email'])]
    #[TestWith([['role' => 'member'], '/email'])]
    #[TestWith([['email' => 'new@example.com', 'role' => 'admin'], '/role'])]
    #[TestWith([['email' => 'new@example.com'], '/role'])]
    public function inviteWithAnInvalidBodyShouldReturn422(array $body, string $pointer): void
    {
        $response = $this->post($this->invitations($this->workspace), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pointer], $this->errorPointers($response));
    }

    #[Test]
    public function inviteOfAnEmailLongerThanAnAccountMayHaveShouldReturn422(): void
    {
        // 181 characters, one over the limit, with every label within its own 63.
        $label = str_repeat('a', 57);
        $email = sprintf('%s@%s.%s.com', $label, $label, str_repeat('b', 61));
        self::assertSame(181, mb_strlen($email));

        $response = $this->post($this->invitations($this->workspace), ['email' => $email, 'role' => 'member']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/email'], $this->errorPointers($response));
    }

    #[Test]
    public function inviteShouldLeaveARecordWithoutTheEmail(): void
    {
        $id = $this->jsonData($this->post($this->invitations($this->workspace), ['email' => 'new@example.com', 'role' => 'viewer']))['id'];

        $records = $this->auditRecords();
        self::assertCount(1, $records);
        self::assertSame(sprintf('Created invitation %s to workspace "Mobile team" as viewer', $id), $records[0]->getMessage());
        self::assertSame($this->user->id(), $records[0]->getActorId());
        self::assertEquals(['old' => ['invitation' => null], 'new' => ['invitation' => ['id' => $id, 'role' => 'viewer']]], $records[0]->getAttributeChanges());
    }

    #[Test]
    #[TestWith([WorkspaceRole::MEMBER])]
    #[TestWith([WorkspaceRole::VIEWER])]
    public function memberWhoIsNotAnOwnerShouldGet403(WorkspaceRole $role): void
    {
        $workspace = $this->workspaceWithTheUserAs($role);
        $invitation = InvitationFactory::createOne(['workspace' => $workspace]);

        $this->get($this->invitations($workspace));
        self::assertResponseStatusCodeSame(403);

        $this->post($this->invitations($workspace), ['email' => 'not-an-email', 'role' => 'admin']);
        self::assertResponseStatusCodeSame(403);

        $this->delete($this->invitation($workspace, $invitation->getId()->toRfc4122()));
        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function strangerShouldGet404(): void
    {
        $invitation = InvitationFactory::createOne();
        $workspace = $invitation->getWorkspace();

        $this->get($this->invitations($workspace));
        self::assertResponseStatusCodeSame(404);

        $this->post($this->invitations($workspace), ['email' => 'not-an-email', 'role' => 'admin']);
        self::assertResponseStatusCodeSame(404);

        $this->delete($this->invitation($workspace, $invitation->getId()->toRfc4122()));
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function getAllShouldListTheWaitingAndTheExpiredNewestFirst(): void
    {
        $inWorkspace = InvitationFactory::new(['workspace' => $this->workspace, 'inviter' => $this->user]);
        $inWorkspace->create(['email' => 'second@example.com', 'createdAt' => new \DateTimeImmutable('-2 days')]);
        $inWorkspace->create(['email' => 'third@example.com', 'createdAt' => new \DateTimeImmutable('-1 day')]);
        $inWorkspace->expired()->create(['email' => 'first@example.com']);
        $cancelled = $inWorkspace->create(['email' => 'cancelled@example.com']);
        $this->delete($this->invitation($this->workspace, $cancelled->getId()->toRfc4122()));
        InvitationFactory::createOne(['email' => 'elsewhere@example.com']);

        $response = $this->get($this->invitations($this->workspace));

        self::assertResponseIsSuccessful();
        self::assertSame(
            [['third@example.com', 'waiting'], ['second@example.com', 'waiting'], ['first@example.com', 'expired']],
            $this->emailsAndStatuses($response),
        );
        self::assertSame(3, $this->json($response)['meta']['page']['total']);
    }

    #[Test]
    public function getAllShouldListAnEmailInvitedAgainAfterExpiryOnlyByItsNewInvitation(): void
    {
        InvitationFactory::new()->expired()->create(['workspace' => $this->workspace, 'email' => 'again@example.com']);
        $this->post($this->invitations($this->workspace), ['email' => 'again@example.com', 'role' => 'member']);
        self::assertResponseStatusCodeSame(201);

        $response = $this->get($this->invitations($this->workspace));

        self::assertSame([['again@example.com', 'waiting']], $this->emailsAndStatuses($response));
        self::assertSame(1, $this->json($response)['meta']['page']['total']);
    }

    #[Test]
    public function getAllShouldListAnEmailInvitedAgainAfterDecliningOnlyByItsNewInvitation(): void
    {
        $declined = InvitationFactory::createOne(['workspace' => $this->workspace, 'email' => 'again@example.com', 'createdAt' => new \DateTimeImmutable('-1 day')]);
        $declined->decline(new \DateTimeImmutable());
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->post($this->invitations($this->workspace), ['email' => 'again@example.com', 'role' => 'member']);
        self::assertResponseStatusCodeSame(201);

        $response = $this->get($this->invitations($this->workspace));

        self::assertSame([['again@example.com', 'waiting']], $this->emailsAndStatuses($response));
        self::assertSame(1, $this->json($response)['meta']['page']['total']);
    }

    #[Test]
    public function getAllShouldNotListAnEmailWhoseNewInvitationWasCancelled(): void
    {
        InvitationFactory::new()->expired()->create(['workspace' => $this->workspace, 'email' => 'again@example.com']);
        $invited = $this->post($this->invitations($this->workspace), ['email' => 'again@example.com', 'role' => 'member']);
        $this->delete($this->invitation($this->workspace, $this->jsonData($invited)['id']));
        self::assertResponseStatusCodeSame(204);

        $response = $this->get($this->invitations($this->workspace));

        self::assertSame([], $this->emailsAndStatuses($response));
        self::assertSame(0, $this->json($response)['meta']['page']['total']);
    }

    #[Test]
    public function getAllShouldTakeTheLaterIdForTheLatestOfInvitationsCreatedInTheSameSecond(): void
    {
        $sameSecond = new \DateTimeImmutable('-1 hour');
        $declined = InvitationFactory::createOne(['workspace' => $this->workspace, 'email' => 'again@example.com', 'createdAt' => $sameSecond]);
        $declined->decline(new \DateTimeImmutable());
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        InvitationFactory::createOne(['workspace' => $this->workspace, 'email' => 'again@example.com', 'createdAt' => $sameSecond]);

        $response = $this->get($this->invitations($this->workspace));

        self::assertSame([['again@example.com', 'waiting']], $this->emailsAndStatuses($response));
    }

    #[Test]
    public function getAllShouldStillListAnEmailInvitedAgainInAnotherWorkspace(): void
    {
        InvitationFactory::new()->expired()->create(['workspace' => $this->workspace, 'email' => 'again@example.com']);
        InvitationFactory::createOne(['email' => 'again@example.com']);

        $response = $this->get($this->invitations($this->workspace));

        self::assertSame([['again@example.com', 'expired']], $this->emailsAndStatuses($response));
        self::assertSame(1, $this->json($response)['meta']['page']['total']);
    }

    #[Test]
    public function getAllShouldGiveOnePageAtATime(): void
    {
        foreach (['oldest' => '-3 days', 'middle' => '-2 days', 'newest' => '-1 day'] as $name => $createdAt) {
            InvitationFactory::createOne(['workspace' => $this->workspace, 'email' => $name.'@example.com', 'createdAt' => new \DateTimeImmutable($createdAt)]);
        }

        $response = $this->get($this->invitations($this->workspace).'?page[number]=2&page[size]=2');

        self::assertResponseIsSuccessful();
        self::assertSame([['oldest@example.com', 'waiting']], $this->emailsAndStatuses($response));
        self::assertSame(3, $this->json($response)['meta']['page']['total']);
        self::assertSame($this->invitations($this->workspace).'?page[number]=1&page[size]=2', $this->json($response)['links']['prev']);
    }

    #[Test]
    #[TestWith(['page[size]=101'])]
    #[TestWith(['page[number]=0'])]
    #[TestWith(['page[number]='])]
    public function getAllWithAnInvalidPageShouldReturn422(string $query): void
    {
        $this->get($this->invitations($this->workspace).'?'.$query);

        self::assertResponseStatusCodeSame(422);
    }

    #[Test]
    public function invitationShouldStandWhenItsInviterHasLeft(): void
    {
        $inviter = UserFactory::createOne(['name' => 'Søren Dahl']);
        $workspace = WorkspaceFactory::new()->withMembers([[$this->user, WorkspaceRole::OWNER]])->create(['owner' => $inviter]);
        $this->actingAs($inviter);
        $this->post($this->invitations($workspace), ['email' => 'new@example.com', 'role' => 'member']);
        $this->post($this->route('api_workspace_leave', ['id' => $workspace->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);

        $this->actingAs($this->user);
        $response = $this->get($this->invitations($workspace));

        self::assertSame([['new@example.com', 'waiting']], $this->emailsAndStatuses($response));
        self::assertSame('Søren Dahl', $this->jsonData($response)[0]['attributes']['inviter_name']);
    }

    #[Test]
    public function invitationShouldStandWhenItsInviterIsNoLongerAnOwner(): void
    {
        $inviter = UserFactory::createOne();
        $workspace = WorkspaceFactory::new()->withMembers([[$inviter, WorkspaceRole::OWNER]])->create(['owner' => $this->user]);
        InvitationFactory::createOne(['workspace' => $workspace, 'inviter' => $inviter, 'email' => 'new@example.com']);

        $this->put($this->route('api_workspace_member_change_role', ['id' => $workspace->getId()->toRfc4122(), 'userId' => $inviter->id()]), ['role' => 'viewer']);
        self::assertResponseIsSuccessful();

        self::assertSame([['new@example.com', 'waiting']], $this->emailsAndStatuses($this->get($this->invitations($workspace))));
    }

    #[Test]
    public function invitationWhoseInviterHasNoAccountAnyMoreShouldBeListedWithoutTheirName(): void
    {
        $inviter = UserFactory::createOne();
        InvitationFactory::createOne(['workspace' => $this->workspace, 'inviter' => $inviter]);
        static::getContainer()->get(EntityManagerInterface::class)->getConnection()->delete('users', ['id' => $inviter->id()]);

        $response = $this->get($this->invitations($this->workspace));

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('inviter_name', $this->jsonData($response)[0]['attributes']);
    }

    #[Test]
    public function cancelShouldEndTheInvitation(): void
    {
        $invitation = InvitationFactory::createOne(['workspace' => $this->workspace, 'role' => WorkspaceRole::VIEWER]);
        $id = $invitation->getId()->toRfc4122();

        $this->delete($this->invitation($this->workspace, $id));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->jsonData($this->get($this->invitations($this->workspace))));
        $records = $this->auditRecords();
        self::assertCount(1, $records);
        self::assertSame(sprintf('Cancelled invitation %s to workspace "Mobile team"', $id), $records[0]->getMessage());
        self::assertSame($this->user->id(), $records[0]->getActorId());
        self::assertEquals(['old' => ['invitation' => ['id' => $id, 'role' => 'viewer']], 'new' => ['invitation' => null]], $records[0]->getAttributeChanges());
    }

    #[Test]
    public function cancelOfAnInvitationThatHasEndedShouldReturn404(): void
    {
        $cancelled = InvitationFactory::createOne(['workspace' => $this->workspace]);
        $expired = InvitationFactory::new()->expired()->create(['workspace' => $this->workspace]);
        $this->delete($this->invitation($this->workspace, $cancelled->getId()->toRfc4122()));

        foreach ([$cancelled, $expired] as $ended) {
            $this->delete($this->invitation($this->workspace, $ended->getId()->toRfc4122()));
            self::assertResponseStatusCodeSame(404);
        }
    }

    #[Test]
    public function cancelOfAnInvitationOfAnotherWorkspaceShouldReturn404AndLeaveItWaiting(): void
    {
        $elsewhere = WorkspaceFactory::createOne(['owner' => $this->user]);
        $invitation = InvitationFactory::createOne(['workspace' => $elsewhere, 'email' => 'new@example.com']);

        $this->delete($this->invitation($this->workspace, $invitation->getId()->toRfc4122()));
        self::assertResponseStatusCodeSame(404);

        self::assertSame([['new@example.com', 'waiting']], $this->emailsAndStatuses($this->get($this->invitations($elsewhere))));
    }

    #[Test]
    public function cancelOfAnUnknownInvitationShouldReturn404(): void
    {
        $response = $this->delete($this->invitation($this->workspace, Uuid::v7()->toRfc4122()));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('There is no such invitation waiting for an answer.', $this->json($response)['errors'][0]['detail']);
    }
}
