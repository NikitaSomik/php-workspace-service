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
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

final class InvitationLinkControllerTest extends ApiTestCase
{
    private const string TOKEN = '3f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e846';

    private User $owner;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne(['name' => 'Anna Müller']);
        $this->workspace = WorkspaceFactory::createOne(['name' => 'Mobile team', 'owner' => $this->owner]);
    }

    private function inviteWithTheLink(InvitationFactory $invitation): string
    {
        return $invitation
            ->withLink(self::TOKEN)
            ->create(['workspace' => $this->workspace, 'inviter' => $this->owner, 'email' => 'new@example.com', 'role' => WorkspaceRole::VIEWER])
            ->getId()->toRfc4122();
    }

    private function view(string $token = self::TOKEN): Response
    {
        return $this->post($this->route('api_invitation_view'), ['token' => $token]);
    }

    private function decline(string $token = self::TOKEN): Response
    {
        return $this->post($this->route('api_invitation_decline'), ['token' => $token]);
    }

    private function end(string $invitationId, string $status): void
    {
        static::getContainer()->get(Connection::class)->update('workspace_invitations', ['status' => $status], ['id' => $invitationId]);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function assertNoSuchInvitation(Response $response): void
    {
        self::assertResponseStatusCodeSame(404);
        self::assertSame(
            [['status' => '404', 'detail' => 'There is no such invitation waiting for an answer.']],
            $this->json($response)['errors'],
        );
    }

    #[Test]
    public function viewShouldShowTheInvitationWithoutAnAccount(): void
    {
        $invitationId = $this->inviteWithTheLink(InvitationFactory::new());

        $response = $this->view();
        $data = $this->jsonData($response);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['type' => 'workspace_invitations', 'id' => $invitationId], ['type' => $data['type'], 'id' => $data['id']]);
        self::assertSame(['workspace_name', 'inviter_name', 'role', 'email', 'expires_at'], array_keys($data['attributes']));
        self::assertSame('Mobile team', $data['attributes']['workspace_name']);
        self::assertSame('Anna Müller', $data['attributes']['inviter_name']);
        self::assertSame('viewer', $data['attributes']['role']);
        self::assertSame('new@example.com', $data['attributes']['email']);
        self::assertEqualsWithDelta(new \DateTimeImmutable('+7 days')->getTimestamp(), new \DateTimeImmutable($data['attributes']['expires_at'])->getTimestamp(), 60);
    }

    #[Test]
    public function viewShouldLeaveOutTheNameOfAnInviterWhoseAccountIsGone(): void
    {
        $this->inviteWithTheLink(InvitationFactory::new());
        static::getContainer()->get(Connection::class)->delete('users', ['id' => $this->owner->id()]);

        $response = $this->view();

        self::assertResponseStatusCodeSame(200);
        self::assertArrayNotHasKey('inviter_name', $this->jsonAttributes($response));
    }

    #[Test]
    public function declineShouldEndTheInvitationWithoutAnAccount(): void
    {
        $this->inviteWithTheLink(InvitationFactory::new());

        $this->decline();

        self::assertResponseStatusCodeSame(204);
        $listed = $this->jsonData($this->actingAs($this->owner)->get($this->route('api_workspace_invitation_get_all', ['id' => $this->workspace->getId()->toRfc4122()])));
        self::assertSame([['new@example.com', 'declined']], array_map(static fn (array $item): array => [$item['attributes']['email'], $item['attributes']['status']], $listed));
    }

    #[Test]
    public function declineShouldBeRecordedWithoutAnActorAndWithoutTheEmail(): void
    {
        $invitationId = $this->inviteWithTheLink(InvitationFactory::new());

        $this->decline();

        $records = static::getContainer()->get(AuditLogRepository::class)->findForEntity(AuditLogEntityType::WORKSPACE, $this->workspace->getId()->toRfc4122());
        self::assertCount(1, $records);
        self::assertNull($records[0]->getActorId());
        self::assertSame(sprintf('Declined invitation %s to workspace "Mobile team"', $invitationId), $records[0]->getMessage());
        self::assertSame(
            ['old' => ['invitation' => ['id' => $invitationId, 'role' => 'viewer']], 'new' => ['invitation' => null]],
            $records[0]->getAttributeChanges(),
        );
    }

    #[Test]
    public function declineShouldFreeThePlaceAndLetTheEmailBeInvitedAgain(): void
    {
        $this->inviteWithTheLink(InvitationFactory::new());
        InvitationFactory::createOne(['workspace' => $this->workspace]);

        $this->decline();
        $this->actingAs($this->owner)->post($this->route('api_workspace_invitation_invite', ['id' => $this->workspace->getId()->toRfc4122()]), ['email' => 'new@example.com', 'role' => 'viewer']);

        self::assertResponseStatusCodeSame(201);
    }

    #[Test]
    #[TestWith(['accepted'])]
    #[TestWith(['declined'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['expired'])]
    public function linkOfAnInvitationThatEndedShouldAnswer404(string $status): void
    {
        $this->end($this->inviteWithTheLink(InvitationFactory::new()), $status);

        $this->assertNoSuchInvitation($this->view());
        $this->assertNoSuchInvitation($this->decline());
    }

    #[Test]
    public function linkOfAnInvitationPastItsExpiryShouldAnswer404(): void
    {
        $this->inviteWithTheLink(InvitationFactory::new()->expired());

        $this->assertNoSuchInvitation($this->view());
        $this->assertNoSuchInvitation($this->decline());
    }

    #[Test]
    public function anUnknownLinkShouldAnswer404(): void
    {
        InvitationFactory::createOne(['workspace' => $this->workspace]);

        $this->assertNoSuchInvitation($this->view('unknown'));
        $this->assertNoSuchInvitation($this->decline('unknown'));
    }

    #[Test]
    #[TestWith(['api_invitation_view', '{}'])]
    #[TestWith(['api_invitation_view', '{"token":""}'])]
    #[TestWith(['api_invitation_decline', '{}'])]
    #[TestWith(['api_invitation_decline', '{"token":""}'])]
    public function anEmptyOrMissingTokenShouldAnswer422(string $route, string $body): void
    {
        $response = $this->sendRaw('POST', $this->route($route), 'application/json', $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/token'], $this->errorPointers($response));
    }

    #[Test]
    public function anAccessTokenThatNoLongerWorksShouldNotBlockTheLink(): void
    {
        $this->inviteWithTheLink(InvitationFactory::new());
        $this->setCookie('access_token', 'expired');

        $this->view();
        self::assertResponseStatusCodeSame(200);

        $this->decline();
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    #[TestWith(['api_invitation_view', self::TOKEN, 200])]
    #[TestWith(['api_invitation_decline', self::TOKEN, 204])]
    #[TestWith(['api_invitation_view', self::TOKEN.'0', 404])]
    #[TestWith(['api_invitation_decline', self::TOKEN.'0', 404])]
    public function theTokenShouldReachNoLogRecord(string $route, string $token, int $status): void
    {
        $this->inviteWithTheLink(InvitationFactory::new());

        $this->post($this->route($route), ['token' => $token]);

        self::assertResponseStatusCodeSame($status);
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');
        $formatter = new JsonFormatter(includeStacktraces: true);
        self::assertNotEmpty($logs->getRecords());
        foreach ($logs->getRecords() as $record) {
            self::assertStringNotContainsString(self::TOKEN, $formatter->format($record));
        }
    }
}
