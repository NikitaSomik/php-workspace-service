<?php

declare(strict_types=1);

namespace App\Tests\Application\Billing;

use App\Auth\Entity\User;
use App\Billing\Enum\Plan;
use App\Billing\Enum\SubscriptionStatus;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Billing\SubscriptionFactory;
use App\Fixtures\Workspace\InvitationFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

final class PlanLimitTest extends ApiTestCase
{
    private User $owner;
    private string $limitModeBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limitModeBefore = $_SERVER['BILLING_LIMITS'];
        $this->owner = UserFactory::createOne();
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        $_SERVER['BILLING_LIMITS'] = $_ENV['BILLING_LIMITS'] = $this->limitModeBefore;
        parent::tearDown();
    }

    /** Everyone but the owner is a viewer: viewers count toward the limit like anyone else. */
    private function workspaceWithMembers(int $members, ?Plan $plan = null, SubscriptionStatus $status = SubscriptionStatus::ACTIVE): Workspace
    {
        $others = array_map(
            static fn (User $user): array => [$user, WorkspaceRole::VIEWER],
            UserFactory::createMany($members - 1),
        );
        $workspace = WorkspaceFactory::new()->withMembers($others)->create(['owner' => $this->owner]);

        if (null !== $plan) {
            SubscriptionFactory::createOne(['workspaceId' => $workspace->getId(), 'plan' => $plan, 'status' => $status]);
        }

        return $workspace;
    }

    private function addSomeone(Workspace $workspace): Response
    {
        return $this->post(
            $this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]),
            ['email' => UserFactory::createOne()->getEmail()],
        );
    }

    private function inviteSomeone(Workspace $workspace): Response
    {
        return $this->post(
            $this->route('api_workspace_invitation_invite', ['id' => $workspace->getId()->toRfc4122()]),
            ['email' => 'new@example.com', 'role' => 'viewer'],
        );
    }

    private function assertRefusedByThePlan(Response $response): void
    {
        self::assertResponseStatusCodeSame(403);
        self::assertSame('plan_limit_exceeded', $this->json($response)['errors'][0]['code']);
    }

    #[Test]
    #[TestWith([2, null])]
    #[TestWith([9, Plan::TEAM])]
    #[TestWith([49, Plan::BUSINESS])]
    public function lastPlaceOfAPlanShouldBeTaken(int $members, ?Plan $plan): void
    {
        $this->addSomeone($this->workspaceWithMembers($members, $plan));

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    #[TestWith([3, null])]
    #[TestWith([10, Plan::TEAM])]
    #[TestWith([50, Plan::BUSINESS])]
    public function aFullPlanShouldRefuseAnotherMember(int $members, ?Plan $plan): void
    {
        $this->assertRefusedByThePlan($this->addSomeone($this->workspaceWithMembers($members, $plan)));
    }

    #[Test]
    public function aFullPlanShouldSayWhatToDoNext(): void
    {
        $error = $this->json($this->addSomeone($this->workspaceWithMembers(3)))['errors'][0];

        self::assertSame('Member limit reached', $error['title']);
        self::assertSame('The Free plan includes 3 members. Move to Team to add up to 10.', $error['detail']);
        self::assertSame(['plan' => 'free', 'limit' => 3, 'used' => 3, 'members' => 3, 'invitations' => 0, 'next_plan' => 'team'], $error['meta']);
    }

    #[Test]
    public function theLastPlanShouldOfferToTalkInsteadOfANextPlan(): void
    {
        $error = $this->json($this->addSomeone($this->workspaceWithMembers(50, Plan::BUSINESS)))['errors'][0];

        self::assertSame('The Business plan includes 50 members. Contact us to add more.', $error['detail']);
        self::assertSame(['plan' => 'business', 'limit' => 50, 'used' => 50, 'members' => 50, 'invitations' => 0], $error['meta']);
    }

    #[Test]
    public function lastPlaceOfAPlanShouldBeHeldByAnInvitation(): void
    {
        $workspace = $this->workspaceWithMembers(1);
        InvitationFactory::createOne(['workspace' => $workspace]);

        $this->inviteSomeone($workspace);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function membersAndWaitingInvitationsShouldFillAPlanTogether(): void
    {
        $workspace = $this->workspaceWithMembers(1);
        InvitationFactory::createMany(2, ['workspace' => $workspace]);

        $response = $this->inviteSomeone($workspace);

        $this->assertRefusedByThePlan($response);
        $error = $this->json($response)['errors'][0];
        self::assertSame('Member limit reached', $error['title']);
        self::assertSame('The Free plan includes 3 members, and waiting invitations count toward them. Cancel invitations, or move to Team to add up to 10.', $error['detail']);
        self::assertSame(['plan' => 'free', 'limit' => 3, 'used' => 3, 'members' => 1, 'invitations' => 2, 'next_plan' => 'team'], $error['meta']);
        self::assertCount(2, InvitationFactory::all());
    }

    #[Test]
    public function theLastPlanFilledWithInvitationsShouldOfferToCancelOneOrToTalk(): void
    {
        $workspace = $this->workspaceWithMembers(49, Plan::BUSINESS);
        InvitationFactory::createOne(['workspace' => $workspace]);

        $error = $this->json($this->inviteSomeone($workspace))['errors'][0];

        self::assertSame('The Business plan includes 50 members, and waiting invitations count toward them. Cancel invitations, or contact us to add more.', $error['detail']);
        self::assertSame(['plan' => 'business', 'limit' => 50, 'used' => 50, 'members' => 49, 'invitations' => 1], $error['meta']);
    }

    #[Test]
    #[TestWith([3])]
    #[TestWith([4])]
    public function aPlanFilledByMembersAloneShouldNotOfferToCancelInvitations(int $members): void
    {
        $workspace = $this->workspaceWithMembers($members);
        InvitationFactory::createOne(['workspace' => $workspace]);

        $error = $this->json($this->inviteSomeone($workspace))['errors'][0];

        self::assertSame('The Free plan includes 3 members. Move to Team to add up to 10.', $error['detail']);
        self::assertSame(1, $error['meta']['invitations']);
    }

    #[Test]
    public function aFullPlanShouldRefuseAnInvitation(): void
    {
        $this->assertRefusedByThePlan($this->inviteSomeone($this->workspaceWithMembers(3)));
    }

    #[Test]
    #[TestWith(['shadow'])]
    #[TestWith(['off'])]
    public function aFullPlanShouldLetAnInvitationThroughUntilLimitsAreOn(string $limitMode): void
    {
        $workspace = $this->workspaceWithMembers(3);
        $_SERVER['BILLING_LIMITS'] = $_ENV['BILLING_LIMITS'] = $limitMode;

        $this->inviteSomeone($workspace);

        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, InvitationFactory::all());
    }

    #[Test]
    public function anExpiredInvitationShouldHoldNoPlace(): void
    {
        $workspace = $this->workspaceWithMembers(1);
        InvitationFactory::new()->expired()->many(2)->create(['workspace' => $workspace]);

        $this->inviteSomeone($workspace);

        self::assertResponseStatusCodeSame(201);
    }

    private function sendAgain(Invitation $invitation): Response
    {
        return $this->post($this->route('api_workspace_invitation_send_again', ['id' => $invitation->getWorkspace()->getId()->toRfc4122(), 'invitationId' => $invitation->getId()->toRfc4122()]), []);
    }

    #[Test]
    public function sendingAgainAnExpiredInvitationShouldTakeTheLastPlace(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        $invitation = InvitationFactory::new()->expired()->create(['workspace' => $workspace]);

        $this->sendAgain($invitation);

        self::assertResponseStatusCodeSame(200);
        $this->assertRefusedByThePlan($this->inviteSomeone($workspace));
    }

    #[Test]
    public function sendingAgainAnExpiredInvitationToAFullWorkspaceShouldBeRefused(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        $invitation = InvitationFactory::new()->expired()->create(['workspace' => $workspace]);
        InvitationFactory::createOne(['workspace' => $workspace]);

        $this->assertRefusedByThePlan($this->sendAgain($invitation));
    }

    #[Test]
    public function sendingAgainAWaitingInvitationShouldKeepThePlaceItHolds(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        $invitation = InvitationFactory::createOne(['workspace' => $workspace]);

        $this->sendAgain($invitation);

        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function aCancelledInvitationShouldFreeItsPlace(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        $invitation = InvitationFactory::createOne(['workspace' => $workspace]);
        $this->assertRefusedByThePlan($this->inviteSomeone($workspace));

        $this->delete($this->route('api_workspace_invitation_cancel', ['id' => $workspace->getId()->toRfc4122(), 'invitationId' => $invitation->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);
        $this->inviteSomeone($workspace);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function invitationsToAnotherWorkspaceShouldHoldNoPlaceHere(): void
    {
        InvitationFactory::createMany(3, ['workspace' => WorkspaceFactory::createOne()]);

        $this->inviteSomeone($this->workspaceWithMembers(2));

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function aPlaceHeldByAnInvitationShouldNotGoToSomeoneAddedDirectly(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        InvitationFactory::createOne(['workspace' => $workspace]);

        $this->assertRefusedByThePlan($this->addSomeone($workspace));
    }

    #[Test]
    public function addingAnInvitedPersonShouldTurnTheirHeldPlaceIntoAMember(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        $person = UserFactory::createOne(['email' => 'invited@example.com']);
        $invitation = InvitationFactory::createOne(['workspace' => $workspace, 'email' => 'invited@example.com']);

        $this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => 'Invited@Example.com']);

        self::assertResponseStatusCodeSame(201);
        self::assertNotNull($workspace->roleOf($person->id()));
        self::assertSame(InvitationStatus::ACCEPTED, $invitation->statusAt(new \DateTimeImmutable()));
        self::assertSame([], $this->jsonData($this->get($this->route('api_workspace_invitation_get_all', ['id' => $workspace->getId()->toRfc4122()]))));
    }

    #[Test]
    public function addingAnInvitedPersonShouldCountOnlyMembers(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        UserFactory::createOne(['email' => 'invited@example.com']);
        InvitationFactory::createOne(['workspace' => $workspace, 'email' => 'invited@example.com']);
        InvitationFactory::createMany(3, ['workspace' => $workspace]);

        $this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => 'invited@example.com']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function addingAnInvitedPersonToAPlanFilledByMembersShouldBeRefusedAndLeaveTheInvitationWaiting(): void
    {
        $workspace = $this->workspaceWithMembers(3);
        UserFactory::createOne(['email' => 'invited@example.com']);
        InvitationFactory::createOne(['workspace' => $workspace, 'email' => 'invited@example.com']);

        $this->assertRefusedByThePlan($this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => 'invited@example.com']));

        $listed = $this->jsonData($this->get($this->route('api_workspace_invitation_get_all', ['id' => $workspace->getId()->toRfc4122()])));
        self::assertSame(['waiting'], array_column(array_column($listed, 'attributes'), 'status'));
    }

    #[Test]
    public function addingSomeoneWhoseInvitationExpiredShouldLeaveItExpired(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        UserFactory::createOne(['email' => 'invited@example.com']);
        $invitation = InvitationFactory::new()->expired()->create(['workspace' => $workspace, 'email' => 'invited@example.com']);

        $this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => 'invited@example.com']);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(InvitationStatus::EXPIRED, $invitation->statusAt(new \DateTimeImmutable()));
    }

    #[Test]
    public function anExpiredInvitationOfSomeoneAddedSinceShouldNotBeSentAgain(): void
    {
        $workspace = $this->workspaceWithMembers(1);
        UserFactory::createOne(['email' => 'invited@example.com']);
        $invitation = InvitationFactory::new()->expired()->create(['workspace' => $workspace, 'email' => 'invited@example.com']);
        $this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => 'invited@example.com']);
        self::assertResponseStatusCodeSame(201);

        $this->sendAgain($invitation);

        self::assertResponseStatusCodeSame(404);
    }

    private function acceptAnInvitationTo(Workspace $workspace): Response
    {
        InvitationFactory::new()->withLink('the-token')->create(['workspace' => $workspace, 'email' => 'invited@example.com']);

        return $this->actingAs(UserFactory::createOne(['email' => 'invited@example.com']))->post($this->route('api_invitation_accept'), ['token' => 'the-token']);
    }

    #[Test]
    public function acceptingShouldCountOnlyMembers(): void
    {
        $workspace = $this->workspaceWithMembers(2);
        InvitationFactory::createMany(2, ['workspace' => $workspace]);

        $this->acceptAnInvitationTo($workspace);

        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    #[TestWith([3])]
    #[TestWith([4])]
    public function acceptingAPlanFilledByMembersShouldBeRefusedWithoutNamingThePlan(int $members): void
    {
        $workspace = $this->workspaceWithMembers($members);

        $response = $this->acceptAnInvitationTo($workspace);

        $this->assertRefusedByThePlan($response);
        self::assertSame(
            [[
                'status' => '403',
                'detail' => 'This workspace has no free place now. Ask whoever invited you to make one; the link will work until the invitation expires.',
                'code' => 'plan_limit_exceeded',
                'title' => 'Workspace is full',
            ]],
            $this->json($response)['errors'],
        );
        $this->actingAs($this->owner);
        self::assertCount($members, $this->jsonData($this->get($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]))));
        $listed = $this->jsonData($this->get($this->route('api_workspace_invitation_get_all', ['id' => $workspace->getId()->toRfc4122()])));
        self::assertSame(['waiting'], array_column(array_column($listed, 'attributes'), 'status'));
    }

    #[Test]
    public function anExpiredLinkToAFullWorkspaceShouldAnswer404(): void
    {
        InvitationFactory::new()->withLink('the-token')->expired()->create(['workspace' => $this->workspaceWithMembers(3), 'email' => 'invited@example.com']);

        $this->actingAs(UserFactory::createOne(['email' => 'invited@example.com']))->post($this->route('api_invitation_accept'), ['token' => 'the-token']);

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    #[TestWith(['shadow'])]
    #[TestWith(['off'])]
    public function aFullPlanShouldLetTheInvitedPersonInUntilLimitsAreOn(string $limitMode): void
    {
        $workspace = $this->workspaceWithMembers(3);
        $_SERVER['BILLING_LIMITS'] = $_ENV['BILLING_LIMITS'] = $limitMode;

        $this->acceptAnInvitationTo($workspace);

        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function aWorkspaceOverItsLimitShouldKeepItsMembersAndRefuseMore(): void
    {
        $workspace = $this->workspaceWithMembers(5);

        $this->assertRefusedByThePlan($this->addSomeone($workspace));

        $members = $this->jsonData($this->get($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()])));
        self::assertCount(5, $members);
    }

    #[Test]
    public function someoneAlreadyInAFullWorkspaceShouldStillBeAConflict(): void
    {
        $colleague = UserFactory::createOne();
        $workspace = WorkspaceFactory::new()
            ->withMembers([[$colleague, WorkspaceRole::MEMBER], [UserFactory::createOne(), WorkspaceRole::MEMBER]])
            ->create(['owner' => $this->owner]);

        $this->post($this->route('api_workspace_member_get_all', ['id' => $workspace->getId()->toRfc4122()]), ['email' => $colleague->getEmail()]);

        self::assertResponseStatusCodeSame(409);
    }

    #[Test]
    public function firstTeamWorkspaceShouldBeCreatedOnFree(): void
    {
        WorkspaceFactory::new()->personal()->create(['owner' => $this->owner]);

        $this->post($this->route('api_workspace_create'), ['name' => 'Mobile team']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function secondTeamWorkspaceOnFreeShouldBeRefused(): void
    {
        WorkspaceFactory::createOne(['owner' => $this->owner]);

        $response = $this->post($this->route('api_workspace_create'), ['name' => 'Mobile team']);

        $this->assertRefusedByThePlan($response);
        self::assertSame(['plan' => 'free', 'limit' => 1, 'used' => 1], $this->json($response)['errors'][0]['meta']);
    }

    #[Test]
    public function aPaidWorkspaceShouldLeaveRoomForOneOnFree(): void
    {
        $this->workspaceWithMembers(1, Plan::TEAM);

        $this->post($this->route('api_workspace_create'), ['name' => 'Mobile team']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function aWorkspaceSomeoneElseOwnsShouldNotCountAgainstTheUser(): void
    {
        WorkspaceFactory::new()->withMembers([[$this->owner, WorkspaceRole::MEMBER]])->create();

        $this->post($this->route('api_workspace_create'), ['name' => 'Mobile team']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function aWorkspaceWhosePaymentIsAwaitedShouldKeepFreesMemberLimit(): void
    {
        $this->assertRefusedByThePlan($this->addSomeone($this->workspaceWithMembers(3, Plan::TEAM, SubscriptionStatus::PENDING)));
    }

    #[Test]
    public function aWorkspaceInGraceShouldKeepItsPlansMemberLimit(): void
    {
        $this->addSomeone($this->workspaceWithMembers(3, Plan::TEAM, SubscriptionStatus::GRACE));

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function aWorkspaceWhoseSubscriptionWasCancelledShouldCountOnFreeAgain(): void
    {
        $this->workspaceWithMembers(1, Plan::TEAM, SubscriptionStatus::CANCELED);

        $this->assertRefusedByThePlan($this->post($this->route('api_workspace_create'), ['name' => 'Mobile team']));
    }
}
