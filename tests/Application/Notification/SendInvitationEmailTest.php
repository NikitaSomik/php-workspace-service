<?php

declare(strict_types=1);

namespace App\Tests\Application\Notification;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\MailFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;

final class SendInvitationEmailTest extends ApiTestCase
{
    private User $owner;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne(['name' => 'Anna Müller', 'email' => 'owner@example.com']);
        $this->workspace = $this->workspaceNamed('Mobile team');
        $this->actingAs($this->owner);
    }

    private function workspaceNamed(string $name): Workspace
    {
        return WorkspaceFactory::createOne(['name' => $name, 'owner' => $this->owner]);
    }

    private function invite(Workspace $workspace): string
    {
        $response = $this->post(
            $this->route('api_workspace_invitation_invite', ['id' => $workspace->getId()->toRfc4122()]),
            ['email' => 'new@example.com', 'role' => 'viewer'],
        );
        self::assertResponseStatusCodeSame(201);

        return $this->jsonData($response)['id'];
    }

    private function relay(): void
    {
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
    }

    private function handleAsTheWorker(): void
    {
        // The worker is another process: it has loaded nothing yet.
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::consumeQueuedMessages('async');
    }

    private function sentEmail(): Email
    {
        self::assertEmailCount(1);

        return $this->lastEmail();
    }

    /** What a failed send handed to Mailer is among its messages too. */
    private function lastEmail(): Email
    {
        $email = array_last(self::getMailerMessages());
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function tokenIn(Email $email): string
    {
        self::assertSame(1, preg_match('~^http://localhost/invitation#([0-9a-f]{64})$~m', (string) $email->getTextBody(), $link));

        return $link[1];
    }

    private function storedHash(string $invitationId): ?string
    {
        /** @var string|null $hash */
        $hash = static::getContainer()->get(Connection::class)->fetchOne('SELECT link_hash FROM workspace_invitations WHERE id = ?', [$invitationId]);

        return $hash;
    }

    /** @return list<LogRecord> */
    private function logRecords(): array
    {
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');

        return array_values($logs->getRecords());
    }

    /** @return list<array{Level, string, array<string, mixed>}> */
    private function notificationRecords(): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): array => [$record->level, $record->message, $record->context],
            array_filter($this->logRecords(), static fn (LogRecord $record): bool => 'notification' === $record->channel),
        ));
    }

    private function assertNotLogged(string $token): void
    {
        $formatter = new JsonFormatter(includeStacktraces: true);
        self::assertNotEmpty($this->logRecords());

        foreach ($this->logRecords() as $record) {
            self::assertStringNotContainsString($token, $formatter->format($record));
        }
    }

    #[Test]
    public function invitedPersonShouldBeToldWhoInvitesThemWhereAndAsWhom(): void
    {
        $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();

        $email = $this->sentEmail();
        self::assertEmailAddressContains($email, 'To', 'new@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'Anna Müller invites you to "Mobile team"');
        self::assertEmailTextBodyContains($email, 'Anna Müller invites you to join the workspace "Mobile team".');
        self::assertEmailTextBodyContains($email, 'Your role there: viewer.');
        self::assertEmailTextBodyContains($email, 'decline');
        self::assertNull($email->getHtmlBody());
        self::assertStringNotContainsString('owner@example.com', $email->toString());
    }

    #[Test]
    public function linkInTheEmailShouldShowTheInvitation(): void
    {
        $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();
        $token = $this->tokenIn($this->sentEmail());

        $response = $this->clearCookies()->post($this->route('api_invitation_view'), ['token' => $token]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Mobile team', $this->jsonAttributes($response)['workspace_name']);
    }

    #[Test]
    public function linkInTheEmailShouldLetTheInvitedPersonIn(): void
    {
        $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();
        $token = $this->tokenIn($this->sentEmail());

        $response = $this->actingAs(UserFactory::createOne(['email' => 'new@example.com']))->post($this->route('api_invitation_accept'), ['token' => $token]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('viewer', $this->jsonAttributes($response)['role']);
    }

    #[Test]
    public function onlyTheHashOfTheLinkShouldBeKeptOnceTheEmailIsSent(): void
    {
        $invitationId = $this->invite($this->workspace);
        self::assertNull($this->storedHash($invitationId));

        $this->relay();
        $this->handleAsTheWorker();

        self::assertSame(hash('sha256', $this->tokenIn($this->sentEmail())), $this->storedHash($invitationId));
    }

    #[Test]
    public function requestShouldOnlyWriteTheFactToTheOutbox(): void
    {
        $this->invite($this->workspace);

        self::assertSame(1, static::getContainer()->get(OutboxRelay::class)->countWaiting());
        self::assertEmailCount(0);
    }

    #[Test]
    public function invitationCancelledBeforeDeliveryShouldSendNothingAndLogWhy(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        $this->delete($this->route('api_workspace_invitation_cancel', ['id' => $this->workspace->getId()->toRfc4122(), 'invitationId' => $invitationId]));
        self::assertResponseStatusCodeSame(204);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertNull($this->storedHash($invitationId));
        self::assertEquals([[Level::Info, 'Invitation email not sent', ['invitation_id' => $invitationId, 'reason' => 'not_waiting']]], $this->notificationRecords());
    }

    #[Test]
    public function invitationExpiredBeforeDeliveryShouldSendNothing(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        static::getContainer()->get(Connection::class)->executeStatement("UPDATE workspace_invitations SET expires_at = NOW() - INTERVAL '1 minute' WHERE id = ?", [$invitationId]);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertNull($this->storedHash($invitationId));
        self::assertEquals([[Level::Info, 'Invitation email not sent', ['invitation_id' => $invitationId, 'reason' => 'not_waiting']]], $this->notificationRecords());
    }

    #[Test]
    public function invitationGoneBeforeDeliveryShouldSendNothing(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        static::getContainer()->get(Connection::class)->delete('workspace_invitations', ['id' => $invitationId]);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertEquals([[Level::Info, 'Invitation email not sent', ['invitation_id' => $invitationId, 'reason' => 'not_waiting']]], $this->notificationRecords());
    }

    #[Test]
    public function aFactDeliveredTwiceShouldSendOneEmail(): void
    {
        $this->invite($this->workspace);
        $this->relay();
        $fact = self::getQueuedMessages('async')[0];
        $this->handleAsTheWorker();

        self::getMessengerTransport('async')->send($fact);
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
    }

    #[Test]
    public function aFailedSendShouldKeepNoLinkAndTheRetryShouldSendOneThatWorks(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(1);

        self::consumeQueuedMessages('async', limit: 1);

        self::assertEmailCount(0);
        self::assertNull($this->storedHash($invitationId));
        $this->assertNotLogged($this->tokenIn($this->lastEmail()));

        $this->handleAsTheWorker();
        $token = $this->tokenIn($this->sentEmail());
        $this->clearCookies()->post($this->route('api_invitation_view'), ['token' => $token]);

        self::assertResponseStatusCodeSame(200);
    }

    private function sendAgain(string $invitationId): void
    {
        $this->post($this->route('api_workspace_invitation_send_again', ['id' => $this->workspace->getId()->toRfc4122(), 'invitationId' => $invitationId]), []);
        self::assertResponseStatusCodeSame(200);
    }

    private function assertLinkAnswers(int $status, string $token): void
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->post($this->route('api_invitation_view'), ['token' => $token]);
        self::assertResponseStatusCodeSame($status);
    }

    #[Test]
    public function linkShouldWorkUntilTheEmailSentAgainReplacesIt(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();
        $old = $this->tokenIn($this->lastEmail());

        $this->sendAgain($invitationId);
        $this->assertLinkAnswers(200, $old);

        $this->relay();
        $this->handleAsTheWorker();
        $this->assertLinkAnswers(404, $old);
        $this->assertLinkAnswers(200, $this->tokenIn($this->lastEmail()));
    }

    #[Test]
    public function linkShouldGoOnWorkingWhenTheEmailSentAgainFails(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();
        $old = $this->tokenIn($this->lastEmail());
        $this->sendAgain($invitationId);
        $this->relay();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(1);

        self::consumeQueuedMessages('async', limit: 1);

        self::assertNotSame($old, $this->tokenIn($this->lastEmail()));
        $this->assertLinkAnswers(200, $old);
    }

    #[Test]
    public function anEmailSentShouldBeLoggedWithTheInvitationOnly(): void
    {
        $invitationId = $this->invite($this->workspace);
        $this->relay();
        $this->handleAsTheWorker();

        self::assertEquals([[Level::Info, 'Invitation email sent', ['invitation_id' => $invitationId]]], $this->notificationRecords());
        $this->assertNotLogged($this->tokenIn($this->sentEmail()));
    }

    #[Test]
    public function lineBreaksInTheNameOfTheWorkspaceShouldNotBreakTheLinesOfTheEmail(): void
    {
        $this->invite($this->workspaceNamed("\u{202E}Mobile\r\nteam\u{2028}\u{202E}\u{061C}one"));
        $this->relay();
        $this->handleAsTheWorker();

        $email = $this->sentEmail();
        self::assertEmailHeaderSame($email, 'Subject', 'Anna Müller invites you to "Mobile team one"');
        self::assertEmailTextBodyContains($email, 'the workspace "Mobile team one".');
    }

    #[Test]
    public function anInviterWhoHasLeftShouldStillBeNamed(): void
    {
        $inviter = UserFactory::createOne(['name' => 'Søren Dahl']);
        $workspace = WorkspaceFactory::new()->withMembers([[$inviter, WorkspaceRole::OWNER]])->create(['owner' => $this->owner]);
        $this->actingAs($inviter)->invite($workspace);
        $this->relay();
        $this->post($this->route('api_workspace_leave', ['id' => $workspace->getId()->toRfc4122()]));
        self::assertResponseStatusCodeSame(204);

        $this->handleAsTheWorker();

        self::assertEmailTextBodyContains($this->sentEmail(), 'Søren Dahl invites you');
    }

    #[Test]
    public function anInviterWhoseAccountIsGoneShouldNotKeepTheEmailFromBeingSent(): void
    {
        $this->invite($this->workspace);
        $this->relay();
        static::getContainer()->get(Connection::class)->delete('users', ['id' => $this->owner->id()]);

        $this->handleAsTheWorker();

        $email = $this->sentEmail();
        self::assertEmailHeaderSame($email, 'Subject', 'You are invited to "Mobile team"');
        self::assertEmailTextBodyContains($email, 'You are invited to join the workspace "Mobile team".');
    }
}
