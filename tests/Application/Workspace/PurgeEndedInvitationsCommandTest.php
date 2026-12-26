<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\Fixtures\Workspace\InvitationFactory;
use App\Workspace\Entity\Invitation;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class PurgeEndedInvitationsCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string MORE_THAN_30_DAYS_AGO = '2026-11-26 09:59:59+00:00';
    private const string THIRTY_DAYS_AGO = '2026-11-26 10:00:00+00:00';

    protected function setUp(): void
    {
        static::mockTime(new \DateTimeImmutable('2026-12-26 10:00:00+00:00'));
    }

    /** Sent a day before it ended, so that it would have expired within the 30 days. */
    private function endedInvitation(string $end, string $endedAt): void
    {
        $at = new \DateTimeImmutable($endedAt);

        InvitationFactory::new(['createdAt' => $at->modify('-1 day')])
            ->afterInstantiate(static fn (Invitation $invitation) => match ($end) {
                'accepted' => $invitation->accept($at),
                'declined' => $invitation->decline($at),
                'cancelled' => $invitation->cancel($at),
            })
            ->create();
    }

    private function expiredInvitation(string $expiredAt): Invitation
    {
        return InvitationFactory::createOne(['createdAt' => new \DateTimeImmutable($expiredAt)->modify('-7 days')]);
    }

    private function purge(): string
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:workspace:purge-ended-invitations'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    #[Test]
    #[TestWith(['accepted'])]
    #[TestWith(['declined'])]
    #[TestWith(['cancelled'])]
    public function invitationThatEndedMoreThan30DaysAgoShouldBeDeleted(string $end): void
    {
        $this->endedInvitation($end, self::MORE_THAN_30_DAYS_AGO);

        self::assertStringContainsString('Deleted 1 invitation(s)', $this->purge());
        self::assertSame(0, InvitationFactory::count());
    }

    #[Test]
    #[TestWith(['accepted'])]
    #[TestWith(['declined'])]
    #[TestWith(['cancelled'])]
    public function invitationThatEndedLaterShouldStay(string $end): void
    {
        $this->endedInvitation($end, self::THIRTY_DAYS_AGO);

        self::assertStringContainsString('Deleted 0 invitation(s)', $this->purge());
        self::assertSame(1, InvitationFactory::count());
    }

    #[Test]
    public function invitationShouldBeDeletedOnceItExpiredMoreThan30DaysAgo(): void
    {
        $this->expiredInvitation(self::MORE_THAN_30_DAYS_AGO);
        $kept = $this->expiredInvitation(self::THIRTY_DAYS_AGO)->getId();

        $this->purge();

        self::assertEquals([$kept], array_map(static fn (Invitation $invitation) => $invitation->getId(), InvitationFactory::all()));
    }

    #[Test]
    public function invitationEndedAsExpiredByAnotherShouldBeDatedByItsExpiry(): void
    {
        $this->expiredInvitation(self::MORE_THAN_30_DAYS_AGO);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE workspace_invitations SET status = 'expired'");

        $this->purge();

        self::assertSame(0, InvitationFactory::count());
    }

    #[Test]
    public function waitingInvitationShouldStayHoweverLongAgoItWasCreated(): void
    {
        InvitationFactory::new(['createdAt' => new \DateTimeImmutable('2026-10-01')])
            ->afterInstantiate(static fn (Invitation $invitation) => $invitation->sendAgain(senderId: 1, now: new \DateTimeImmutable('2026-12-25')))
            ->create();

        $this->purge();

        self::assertSame(1, InvitationFactory::count());
    }

    #[Test]
    public function invitationThatEndedBeforeItsEndWasStoredShouldBeDatedByItsExpiry(): void
    {
        $this->endedInvitation('cancelled', '2026-11-19 09:00:00+00:00');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE workspace_invitations SET ended_at = NULL, expires_at = ?', [self::THIRTY_DAYS_AGO]);

        $this->purge();

        self::assertSame(1, InvitationFactory::count());
    }
}
