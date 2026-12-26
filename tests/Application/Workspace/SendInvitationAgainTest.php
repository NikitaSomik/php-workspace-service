<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Repository\AuditLogRepository;
use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\InvitationFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class SendInvitationAgainTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private const int DAY = 86400;

    private MockClock $clock;
    private User $owner;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = static::mockTime(new \DateTimeImmutable('2026-12-26 10:00:00+00:00'));
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->owner = UserFactory::createOne();
        $this->workspace = WorkspaceFactory::createOne(['name' => 'Mobile team', 'owner' => $this->owner]);
        $this->actingAs($this->owner);
    }

    private function pass(int $seconds): void
    {
        $this->clock->sleep($seconds);
        $this->actingAs($this->owner);
    }

    private function invite(string $email = 'new@example.com', ?Workspace $workspace = null): Response
    {
        return $this->post(
            $this->route('api_workspace_invitation_invite', ['id' => ($workspace ?? $this->workspace)->getId()->toRfc4122()]),
            ['email' => $email, 'role' => 'viewer'],
        );
    }

    private function invited(string $email = 'new@example.com'): string
    {
        $response = $this->invite($email);
        self::assertResponseStatusCodeSame(201);

        return $this->jsonData($response)['id'];
    }

    private function sendAgain(string $invitationId, ?Workspace $workspace = null): Response
    {
        return $this->post(
            $this->route('api_workspace_invitation_send_again', ['id' => ($workspace ?? $this->workspace)->getId()->toRfc4122(), 'invitationId' => $invitationId]),
            [],
        );
    }

    private function cancel(string $invitationId): void
    {
        $this->delete($this->route('api_workspace_invitation_cancel', ['id' => $this->workspace->getId()->toRfc4122(), 'invitationId' => $invitationId]));
        self::assertResponseStatusCodeSame(204);
    }

    /** Rows as they would be had the user sent them, over workspaces of many owners. */
    private function sentLately(int $count, User $sender, string $status = 'waiting', int $secondsAgo = 3600): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $workspaceId = WorkspaceFactory::createOne()->getId()->toRfc4122();
        $sentAt = $this->clock->now()->modify(sprintf('-%d seconds', $secondsAgo));

        for ($i = 0; $i < $count; ++$i) {
            $connection->insert('workspace_invitations', [
                'id' => Uuid::v7()->toRfc4122(),
                'workspace_id' => $workspaceId,
                'email' => sprintf('%s-%d-%d@example.com', $status, $secondsAgo, $i),
                'role' => 'member',
                'inviter_id' => $sender->id(),
                'status' => $status,
                'created_at' => $sentAt->format(\DATE_ATOM),
                'expires_at' => $sentAt->modify('+7 days')->format(\DATE_ATOM),
                'message_count' => 1,
                'last_message_at' => $sentAt->format(\DATE_ATOM),
                'last_sender_id' => $sender->id(),
            ]);
        }
    }

    private function assertRefusedAsTooMany(Response $response, string $code, int $retryAfter): void
    {
        self::assertResponseStatusCodeSame(429);
        self::assertSame($code, $this->json($response)['errors'][0]['code']);
        self::assertSame(
            match ($code) {
                'invitation_emails_exhausted' => 'This email has got as many messages from this workspace as it may without an answer. Try again later.',
                'unanswered_invitations' => 'Too many of the invitations you sent in the last 24 hours were not accepted. Try again later.',
            },
            $this->json($response)['errors'][0]['detail'],
        );
        self::assertResponseHeaderSame('Retry-After', (string) $retryAfter);
    }

    #[Test]
    public function sendingAgainShouldGiveSevenMoreDaysAndPublishAnotherEmail(): void
    {
        $invitationId = $this->invited();
        $this->pass(2 * self::DAY);

        $response = $this->sendAgain($invitationId);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($invitationId, $this->jsonData($response)['id']);
        self::assertSame('waiting', $this->jsonAttributes($response)['status']);
        self::assertSame('viewer', $this->jsonAttributes($response)['role']);
        self::assertSame('2026-12-26T10:00:00+00:00', $this->jsonAttributes($response)['created_at']);
        self::assertSame('2027-01-04T10:00:00+00:00', $this->jsonAttributes($response)['expires_at']);
        self::assertSame(2, static::getContainer()->get(OutboxRelay::class)->countWaiting());
    }

    #[Test]
    public function sendingAgainAnExpiredInvitationShouldMakeItWaitAgain(): void
    {
        $invitationId = $this->invited();
        $this->pass(8 * self::DAY);

        $response = $this->sendAgain($invitationId);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('waiting', $this->jsonAttributes($response)['status']);
        self::assertSame('2027-01-10T10:00:00+00:00', $this->jsonAttributes($response)['expires_at']);
    }

    #[Test]
    public function sendingAgainShouldLeaveARecordWithoutTheEmail(): void
    {
        $invitationId = $this->invited();
        $this->pass(self::DAY);

        $this->sendAgain($invitationId);

        $records = static::getContainer()->get(AuditLogRepository::class)->findForEntity(AuditLogEntityType::WORKSPACE, $this->workspace->getId()->toRfc4122());
        self::assertCount(2, $records);
        $record = array_find($records, static fn ($record): bool => str_starts_with($record->getMessage(), 'Sent'));
        self::assertNotNull($record);
        self::assertSame(sprintf('Sent invitation %s to workspace "Mobile team" again', $invitationId), $record->getMessage());
        self::assertSame($this->owner->id(), $record->getActorId());
        self::assertEquals([
            'old' => ['invitation' => ['id' => $invitationId, 'expires_at' => '2027-01-02T10:00:00+00:00']],
            'new' => ['invitation' => ['id' => $invitationId, 'expires_at' => '2027-01-03T10:00:00+00:00']],
        ], $record->getAttributeChanges());
    }

    #[Test]
    #[TestWith(['accepted'])]
    #[TestWith(['declined'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['expired'])]
    public function sendingAgainAnEndedInvitationShouldReturn404(string $status): void
    {
        $invitationId = $this->invited();
        static::getContainer()->get(Connection::class)->update('workspace_invitations', ['status' => $status], ['id' => $invitationId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->sendAgain($invitationId);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, static::getContainer()->get(OutboxRelay::class)->countWaiting());
    }

    #[Test]
    public function sendingAgainAnInvitationOfAnotherWorkspaceShouldReturn404(): void
    {
        $another = WorkspaceFactory::createOne(['owner' => $this->owner]);

        $this->sendAgain($this->invited(), $another);

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    #[TestWith([WorkspaceRole::MEMBER])]
    #[TestWith([WorkspaceRole::VIEWER])]
    public function memberWhoIsNotAnOwnerShouldGet403(WorkspaceRole $role): void
    {
        $workspace = WorkspaceFactory::new()->withMembers([[$this->owner, $role]])->create();
        $invitation = InvitationFactory::createOne(['workspace' => $workspace]);

        $this->sendAgain($invitation->getId()->toRfc4122(), $workspace);

        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function strangerShouldGet404(): void
    {
        $invitation = InvitationFactory::createOne();

        $this->sendAgain($invitation->getId()->toRfc4122(), $invitation->getWorkspace());

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function withoutASessionShouldGet401(): void
    {
        $invitationId = $this->invited();

        $this->clearCookies()->sendAgain($invitationId);

        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function fifthMessageShouldBeRefusedUntilSevenDaysPassWithoutOne(): void
    {
        $invitationId = $this->invited();

        for ($message = 2; $message <= 4; ++$message) {
            $this->pass(3 * self::DAY);
            $this->sendAgain($invitationId);
            self::assertResponseStatusCodeSame(200);
        }

        $this->pass(self::DAY);
        $this->assertRefusedAsTooMany($this->sendAgain($invitationId), 'invitation_emails_exhausted', retryAfter: 6 * self::DAY);
        self::assertSame(4, static::getContainer()->get(OutboxRelay::class)->countWaiting());

        $this->pass(6 * self::DAY - 1);
        $this->assertRefusedAsTooMany($this->sendAgain($invitationId), 'invitation_emails_exhausted', retryAfter: 1);

        $this->pass(1);
        $this->sendAgain($invitationId);
        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function cancellingAndInvitingAgainShouldNotStartTheCountAnew(): void
    {
        for ($message = 1; $message <= 4; ++$message) {
            $this->cancel($this->invited());
        }

        $this->pass(60);
        $this->assertRefusedAsTooMany($this->invite('NEW@example.com'), 'invitation_emails_exhausted', retryAfter: 7 * self::DAY - 60);

        $this->invite('another@example.com');
        self::assertResponseStatusCodeSame(201);
        $this->invite(workspace: WorkspaceFactory::createOne(['owner' => $this->owner]));
        self::assertResponseStatusCodeSame(201);

        $this->pass(7 * self::DAY - 60);
        $this->invite();
        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function acceptingShouldStartTheCountAnew(): void
    {
        $invitationId = $this->invited();

        for ($message = 2; $message <= 4; ++$message) {
            $this->sendAgain($invitationId);
            self::assertResponseStatusCodeSame(200);
        }

        static::getContainer()->get(Connection::class)->update('workspace_invitations', ['status' => 'accepted'], ['id' => $invitationId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $newInvitationId = $this->invited();
        $this->sendAgain($newInvitationId);

        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function hundredUnansweredShouldRefuseTheNextOfThatUserOnly(): void
    {
        $colleague = UserFactory::createOne();
        $workspace = WorkspaceFactory::createOne(['owner' => $colleague]);
        $invitationId = $this->invited('waiting@example.com');
        $this->pass(2 * self::DAY);
        $this->sentLately(40, $this->owner);
        $this->sentLately(30, $this->owner, 'cancelled', secondsAgo: 7200);
        $this->sentLately(29, $this->owner, 'declined');
        $this->invited('the-hundredth@example.com');

        // 30 of them leave the 24 hours together, two hours after they were sent.
        $this->assertRefusedAsTooMany($this->invite(), 'unanswered_invitations', retryAfter: self::DAY - 7200);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->assertRefusedAsTooMany($this->sendAgain($invitationId), 'unanswered_invitations', retryAfter: self::DAY - 7200);

        $this->actingAs($colleague)->invite(workspace: $workspace);
        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function moreThanAHundredUnansweredShouldWaitUntilFewerThanAHundredAreLeft(): void
    {
        $this->sentLately(3, $this->owner, secondsAgo: 7200);
        $this->sentLately(99, $this->owner, secondsAgo: 3600);

        $this->assertRefusedAsTooMany($this->invite(), 'unanswered_invitations', retryAfter: self::DAY - 7200);

        $this->pass(self::DAY - 7201);
        $this->assertRefusedAsTooMany($this->invite(), 'unanswered_invitations', retryAfter: 1);

        $this->pass(1);
        $this->invite();
        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function acceptedAndOlderInvitationsShouldNotCountAsUnanswered(): void
    {
        $this->sentLately(99, $this->owner);
        $this->sentLately(5, $this->owner, 'accepted');
        $this->sentLately(5, $this->owner, secondsAgo: self::DAY);

        $this->invite();

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function invitationSentAgainShouldCountOnceAmongTheUnanswered(): void
    {
        $this->sentLately(98, $this->owner);
        $invitationId = $this->invited();

        $this->sendAgain($invitationId);
        self::assertResponseStatusCodeSame(200);
        $this->invited('the-hundredth@example.com');

        $this->sendAgain($invitationId);
        self::assertResponseStatusCodeSame(200);
        $this->assertRefusedAsTooMany($this->invite('one-more@example.com'), 'unanswered_invitations', retryAfter: self::DAY - 3600);
    }

    #[Test]
    public function sendingAgainShouldCountForWhoPressedItAndNotForWhoInvited(): void
    {
        $colleague = UserFactory::createOne();
        $workspace = WorkspaceFactory::new()->withMembers([[$colleague, WorkspaceRole::OWNER]])->create(['owner' => $this->owner]);
        $this->sentLately(99, $this->owner);
        $this->sentLately(99, $colleague);
        $response = $this->invite(workspace: $workspace);
        self::assertResponseStatusCodeSame(201);

        $this->actingAs($colleague)->sendAgain($this->jsonData($response)['id'], $workspace);
        self::assertResponseStatusCodeSame(200);

        $this->assertRefusedAsTooMany($this->invite('one-more@example.com', $workspace), 'unanswered_invitations', retryAfter: self::DAY - 3600);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->actingAs($this->owner)->invite('one-more@example.com');
        self::assertResponseStatusCodeSame(201);
    }
}
