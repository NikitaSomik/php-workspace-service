<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workspace\Entity;

use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Exception\InvitationEmailsExhaustedException;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\ValueObject\InvitationToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class InvitationTest extends TestCase
{
    private const string CREATED = '2026-04-01 10:00:00';
    private const string LAST_SECOND = '2026-04-08 09:59:59';
    private const string EXPIRY = '2026-04-08 10:00:00';

    private function invitation(string $email = 'colleague@example.com', string $createdAt = self::CREATED): Invitation
    {
        $at = new \DateTimeImmutable($createdAt);

        return new Invitation(
            id: Uuid::v7(),
            workspace: new Workspace(Uuid::v7(), 'Mobile team', 1, $at),
            email: $email,
            role: WorkspaceRole::MEMBER,
            inviterId: 1,
            createdAt: $at,
        );
    }

    #[Test]
    public function invitationShouldKeepItsEmailInLowerCase(): void
    {
        self::assertSame('müller@example.com', $this->invitation('MÜLLER@Example.com')->getEmail());
    }

    #[Test]
    public function invitationShouldWaitForSevenDaysAndThenExpire(): void
    {
        $invitation = $this->invitation();

        self::assertEquals(new \DateTimeImmutable(self::EXPIRY), $invitation->getExpiresAt());
        self::assertSame(InvitationStatus::WAITING, $invitation->statusAt(new \DateTimeImmutable(self::LAST_SECOND)));
        self::assertSame(InvitationStatus::EXPIRED, $invitation->statusAt(new \DateTimeImmutable(self::EXPIRY)));
    }

    #[Test]
    public function cancelledInvitationShouldStayCancelledAfterItsExpiry(): void
    {
        $invitation = $this->invitation();

        $invitation->cancel(new \DateTimeImmutable(self::LAST_SECOND));

        self::assertSame(InvitationStatus::CANCELLED, $invitation->statusAt(new \DateTimeImmutable(self::LAST_SECOND)));
        self::assertSame(InvitationStatus::CANCELLED, $invitation->statusAt(new \DateTimeImmutable(self::EXPIRY)));
    }

    #[Test]
    public function invitationShouldEndOnlyOnce(): void
    {
        $invitation = $this->invitation();
        $invitation->cancel(new \DateTimeImmutable(self::CREATED));

        $this->expectException(InvitationNotFoundException::class);

        $invitation->cancel(new \DateTimeImmutable(self::CREATED));
    }

    #[Test]
    public function expiredInvitationShouldNotBeCancelled(): void
    {
        $this->expectException(InvitationNotFoundException::class);

        $this->invitation()->cancel(new \DateTimeImmutable(self::EXPIRY));
    }

    #[Test]
    public function acceptedInvitationShouldStayAcceptedAfterItsExpiry(): void
    {
        $invitation = $this->invitation();

        $invitation->accept(new \DateTimeImmutable(self::LAST_SECOND));

        self::assertSame(InvitationStatus::ACCEPTED, $invitation->statusAt(new \DateTimeImmutable(self::EXPIRY)));
    }

    #[Test]
    public function expiredInvitationShouldNotBeAccepted(): void
    {
        $this->expectException(InvitationNotFoundException::class);

        $this->invitation()->accept(new \DateTimeImmutable(self::EXPIRY));
    }

    #[Test]
    public function declinedInvitationShouldStayDeclinedAfterItsExpiry(): void
    {
        $invitation = $this->invitation();

        $invitation->decline(new \DateTimeImmutable(self::LAST_SECOND));

        self::assertSame(InvitationStatus::DECLINED, $invitation->statusAt(new \DateTimeImmutable(self::EXPIRY)));
    }

    #[Test]
    public function invitationShouldBeForItsEmailInAnyCaseAndForNoOther(): void
    {
        $invitation = $this->invitation('MÜLLER@example.com');

        self::assertTrue($invitation->isFor('müller@example.com'));
        self::assertTrue($invitation->isFor('MÜLLER@EXAMPLE.COM'));
        self::assertFalse($invitation->isFor('muller@example.com'));
    }

    #[Test]
    public function newLinkShouldReplaceTheOldOne(): void
    {
        $invitation = $this->invitation();
        $first = InvitationToken::generate();
        $second = InvitationToken::generate();
        self::assertFalse($invitation->hasLink($first));

        $invitation->replaceLink($first);
        self::assertTrue($invitation->hasLink($first));

        $invitation->replaceLink($second);
        self::assertFalse($invitation->hasLink($first));
        self::assertTrue($invitation->hasLink($second));
    }

    #[Test]
    public function invitationShouldNotBeEndedAsExpiredWhileItWaits(): void
    {
        $this->expectException(\LogicException::class);

        $this->invitation()->endExpired(new \DateTimeImmutable(self::LAST_SECOND));
    }

    private function invitationSentFourTimes(): Invitation
    {
        $invitation = $this->invitation();

        foreach (['2026-04-02 10:00:00', '2026-04-03 10:00:00', '2026-04-04 10:00:00'] as $at) {
            $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable($at));
        }

        return $invitation;
    }

    #[Test]
    public function invitationSentAgainShouldWaitSevenDaysFromThen(): void
    {
        $invitation = $this->invitation();

        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-10 10:00:00'));

        self::assertEquals(new \DateTimeImmutable('2026-04-17 10:00:00'), $invitation->getExpiresAt());
        self::assertEquals(new \DateTimeImmutable(self::CREATED), $invitation->getCreatedAt());
        self::assertSame(InvitationStatus::WAITING, $invitation->statusAt(new \DateTimeImmutable('2026-04-10 10:00:00')));
    }

    #[Test]
    public function endedInvitationShouldNotBeSentAgain(): void
    {
        $invitation = $this->invitation();
        $invitation->decline(new \DateTimeImmutable(self::CREATED));

        $this->expectException(InvitationNotFoundException::class);

        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable(self::CREATED));
    }

    #[Test]
    public function fifthMessageShouldBeRefusedLessThanSevenDaysAfterTheFourth(): void
    {
        $invitation = $this->invitationSentFourTimes();

        try {
            $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-11 09:59:58'));
            self::fail('The fifth message was let through.');
        } catch (InvitationEmailsExhaustedException $exhausted) {
            self::assertSame(2, $exhausted->retryAfterSeconds());
        }

        self::assertEquals(new \DateTimeImmutable('2026-04-11 10:00:00'), $invitation->getExpiresAt());
    }

    #[Test]
    public function countOfMessagesShouldStartAnewAfterSevenDaysWithoutOne(): void
    {
        $invitation = $this->invitationSentFourTimes();

        foreach (['2026-04-11 10:00:00', '2026-04-11 10:00:01', '2026-04-11 10:00:02', '2026-04-11 10:00:03'] as $at) {
            $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable($at));
        }

        $this->expectException(InvitationEmailsExhaustedException::class);

        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-11 10:00:04'));
    }

    #[Test]
    public function newInvitationShouldTakeOverTheCountOfTheOneBefore(): void
    {
        $previous = $this->invitation();
        $previous->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-02 10:00:00'));
        $previous->cancel(new \DateTimeImmutable('2026-04-02 10:00:00'));
        $invitation = $this->invitation(createdAt: '2026-04-03 10:00:00');
        $invitation->takeOverMessageCountOf($previous);
        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-03 11:00:00'));

        $this->expectException(InvitationEmailsExhaustedException::class);

        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-03 12:00:00'));
    }

    #[Test]
    public function newInvitationAfterFourUnansweredMessagesShouldBeRefused(): void
    {
        $this->expectException(InvitationEmailsExhaustedException::class);

        $this->invitation(createdAt: '2026-04-05 10:00:00')->takeOverMessageCountOf($this->invitationSentFourTimes());
    }

    #[Test]
    public function newInvitationAfterAnAcceptedOneShouldStartTheCountAnew(): void
    {
        $previous = $this->invitationSentFourTimes();
        $previous->accept(new \DateTimeImmutable('2026-04-05 09:00:00'));
        $invitation = $this->invitation(createdAt: '2026-04-05 10:00:00');

        $invitation->takeOverMessageCountOf($previous);

        foreach (['2026-04-05 11:00:00', '2026-04-05 12:00:00', '2026-04-05 13:00:00'] as $at) {
            $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable($at));
        }

        $this->expectException(InvitationEmailsExhaustedException::class);

        $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-04-05 14:00:00'));
    }
}
