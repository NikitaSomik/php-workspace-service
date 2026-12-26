<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\AuditLog\Entity\AuditLog;
use App\Auth\Repository\UserRepository;
use App\Tests\ApiTestCase;
use App\Tests\Support\RivalRequest;
use App\Workspace\Contract\InvitationLinks;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Uid\Uuid;

/**
 * The rival request runs on a connection of its own and sees only committed rows,
 * so the users and the workspace are committed beside the test's transaction and removed after each test.
 */
final class ConcurrentInvitationTest extends ApiTestCase
{
    private const string TOKEN = 'the-token-of-the-link';

    private static ?Connection $committed = null;
    private int $ownerId;
    private string $workspaceId;

    protected function setUp(): void
    {
        parent::setUp();
        $now = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->ownerId = $this->insertUser('concurrent-invitation@example.com');
        $this->workspaceId = Uuid::v7()->toRfc4122();
        $this->committed()->insert('workspaces', ['id' => $this->workspaceId, 'name' => 'Mobile team', 'created_at' => $now]);
        $this->committed()->insert('workspace_members', ['workspace_id' => $this->workspaceId, 'user_id' => $this->ownerId, 'role' => 'owner', 'joined_at' => $now]);
        $this->actingAs(static::getContainer()->get(UserRepository::class)->find($this->ownerId));
    }

    protected function tearDown(): void
    {
        // The request's transaction keeps the rows it touched locked until it is rolled back,
        // which the bundle would only do when the next test starts.
        StaticDriver::rollBack();
        $this->committed()->delete('workspaces', ['id' => $this->workspaceId]);
        $this->committed()->delete('users', ['id' => $this->ownerId]);
        $this->committed()->delete('users', ['email' => 'new@example.com']);
        StaticDriver::beginTransaction();

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$committed?->close();
        self::$committed = null;

        parent::tearDownAfterClass();
    }

    #[Test]
    public function emailInvitedByAnotherRequestMeanwhileShouldReturn409(): void
    {
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Workspace::class, $this->inviteTheSameEmail(...));

        $this->invite();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(409);
    }

    #[Test]
    public function lastPlaceTakenByAnotherRequestMeanwhileShouldReturn403(): void
    {
        $this->insertInvitation($this->committed(), 'waiting@example.com');
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Workspace::class, function (Connection $rival): void {
            $this->lockWorkspace($rival);
            $this->insertInvitation($rival, 'rival@example.com');
        });

        $this->invite();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(403);
    }

    #[Test]
    public function anotherRequestShouldWaitForTheInvitationBeingCreated(): void
    {
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runBeforeSaving(Invitation::class, $this->inviteTheSameEmail(...));

        $this->invite();

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    public function cancelOfAnInvitationCancelledByAnotherRequestMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Workspace::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->cancel($invitationId);

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function anotherRequestShouldWaitForTheInvitationBeingCancelled(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->cancel($invitationId);

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function sendingAgainAnInvitationCancelledByAnotherRequestMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Workspace::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->sendAgain($invitationId);

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function anotherRequestShouldWaitForTheInvitationBeingSentAgain(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->sendAgain($invitationId);

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function purgeShouldWaitForTheExpiredInvitationBeingSentAgain(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $this->committed()->update('workspace_invitations', ['expires_at' => (new \DateTimeImmutable('-31 days'))->format(\DATE_ATOM)], ['id' => $invitationId]);
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, static fn (Connection $rival) => $rival->delete('workspace_invitations', ['id' => $invitationId]));

        $this->sendAgain($invitationId);

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function declineOfAnInvitationCancelledByAnotherRequestMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->decline();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function declineByALinkReplacedMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, static fn (Connection $rival) => $rival->update('workspace_invitations', ['link_hash' => hash('sha256', 'newer')], ['id' => $invitationId]));

        $this->decline();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function anotherRequestShouldWaitForTheInvitationBeingDeclined(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runBeforeSaving(AuditLog::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->decline();

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function cancelShouldWaitForTheLinkBeingReplaced(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $link = static::getContainer()->get(InvitationLinks::class)->replaceLinkOf(Uuid::fromString($invitationId));

        self::assertFalse($rival->succeeded());
        self::assertNotNull($link);
    }

    #[Test]
    public function invitationAcceptedTwiceAtOnceShouldMakeOneMember(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $invitedId = $this->signInAsTheInvited();
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, function (Connection $rival) use ($invitationId, $invitedId): void {
            $this->lockWorkspace($rival);
            $rival->update('workspace_invitations', ['status' => 'accepted'], ['id' => $invitationId]);
            $rival->insert('workspace_members', ['workspace_id' => $this->workspaceId, 'user_id' => $invitedId, 'role' => 'member', 'joined_at' => (new \DateTimeImmutable())->format(\DATE_ATOM)]);
        });

        $this->accept();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, (int) $this->committed()->fetchOne('SELECT COUNT(*) FROM workspace_members WHERE user_id = ?', [$invitedId]));
    }

    #[Test]
    public function acceptOfAnInvitationCancelledByAnotherRequestMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $this->signInAsTheInvited();
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->accept();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function acceptByALinkReplacedMeanwhileShouldReturn404(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $this->signInAsTheInvited();
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(Invitation::class, static fn (Connection $rival) => $rival->update('workspace_invitations', ['link_hash' => hash('sha256', 'newer')], ['id' => $invitationId]));

        $this->accept();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function anotherRequestShouldWaitForTheInvitationBeingAccepted(): void
    {
        $invitationId = $this->insertInvitation($this->committed());
        $this->signInAsTheInvited();
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runBeforeSaving(AuditLog::class, fn (Connection $rival) => $this->cancelInvitation($rival, $invitationId));

        $this->accept();

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(200);
    }

    private function signInAsTheInvited(): int
    {
        $invitedId = $this->insertUser('new@example.com');
        $this->actingAs(static::getContainer()->get(UserRepository::class)->find($invitedId));

        return $invitedId;
    }

    private function insertUser(string $email): int
    {
        $now = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->committed()->insert('users', [
            'name' => 'Anna Müller',
            'email' => $email,
            'password' => 'not-used',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $this->committed()->lastInsertId();
    }

    private function accept(): void
    {
        $this->post($this->route('api_invitation_accept'), ['token' => self::TOKEN]);
    }

    private function decline(): void
    {
        $this->post($this->route('api_invitation_decline'), ['token' => self::TOKEN]);
    }

    private function cancel(string $invitationId): void
    {
        $this->delete($this->route('api_workspace_invitation_cancel', ['id' => $this->workspaceId, 'invitationId' => $invitationId]));
    }

    private function sendAgain(string $invitationId): void
    {
        $this->post($this->route('api_workspace_invitation_send_again', ['id' => $this->workspaceId, 'invitationId' => $invitationId]), []);
    }

    private function invite(): void
    {
        $this->post($this->route('api_workspace_invitation_invite', ['id' => $this->workspaceId]), ['email' => 'new@example.com', 'role' => 'member']);
    }

    private function inviteTheSameEmail(Connection $rival): void
    {
        $this->lockWorkspace($rival);
        $this->insertInvitation($rival);
    }

    private function cancelInvitation(Connection $rival, string $invitationId): void
    {
        $this->lockWorkspace($rival);
        $rival->update('workspace_invitations', ['status' => 'cancelled'], ['id' => $invitationId]);
    }

    private function lockWorkspace(Connection $rival): void
    {
        $rival->executeQuery('SELECT id FROM workspaces WHERE id = ? FOR UPDATE', [$this->workspaceId]);
    }

    private function insertInvitation(Connection $connection, string $email = 'new@example.com'): string
    {
        $id = Uuid::v7()->toRfc4122();
        $connection->insert('workspace_invitations', [
            'id' => $id,
            'workspace_id' => $this->workspaceId,
            'email' => $email,
            'role' => 'member',
            'inviter_id' => $this->ownerId,
            'status' => 'waiting',
            'link_hash' => 'new@example.com' === $email ? hash('sha256', self::TOKEN) : null,
            'created_at' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'expires_at' => (new \DateTimeImmutable('+7 days'))->format(\DATE_ATOM),
            'message_count' => 1,
            'last_message_at' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'last_sender_id' => $this->ownerId,
        ]);

        return $id;
    }

    private function committed(): Connection
    {
        return self::$committed ??= DriverManager::getConnection(static::getContainer()->get(Connection::class)->getParams());
    }
}
