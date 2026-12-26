<?php

declare(strict_types=1);

namespace App\Tests\Unit\Billing;

use App\Billing\Enum\LimitMode;
use App\Billing\Enum\Plan;
use App\Billing\Exception\PlanLimitExceededException;
use App\Billing\Service\SwitchablePlanLimits;
use App\Workspace\Contract\MeetingLimits;
use App\Workspace\Contract\PlanLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final class SwitchablePlanLimitsTest extends TestCase
{
    private function refusingLimits(): PlanLimits
    {
        $limits = $this->createStub(PlanLimits::class);
        $limits->method('ensureHasFreePlace')->willThrowException(PlanLimitExceededException::forPlaces(Plan::FREE, members: 2, invitations: 1));
        $limits->method('ensureHasPlaceForTheInvited')->willThrowException(PlanLimitExceededException::forTheInvited(Plan::FREE, members: 3));
        $limits->method('ensureCanCreateTeamWorkspace')->willThrowException(PlanLimitExceededException::forTeamWorkspaces(1));

        return $limits;
    }

    #[Test]
    public function offShouldNotAskTheRules(): void
    {
        $limits = $this->createMock(PlanLimits::class);
        $limits->expects(self::never())->method('ensureHasFreePlace');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        (new SwitchablePlanLimits($limits, LimitMode::OFF, $logger))->ensureHasFreePlace(Uuid::v7(), members: 2, invitations: 1);
    }

    #[Test]
    public function shadowShouldRecordARefusalAndLetItPass(): void
    {
        $workspaceId = Uuid::v7();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Plan limit reached in shadow mode.',
            ['workspace_id' => $workspaceId->toRfc4122(), 'plan' => 'free', 'limit' => 3, 'used' => 3, 'members' => 2, 'invitations' => 1, 'next_plan' => 'team'],
        );

        (new SwitchablePlanLimits($this->refusingLimits(), LimitMode::SHADOW, $logger))->ensureHasFreePlace($workspaceId, members: 2, invitations: 1);
    }

    #[Test]
    public function shadowShouldRecordTheNumbersTheInvitedPersonIsNotTold(): void
    {
        $workspaceId = Uuid::v7();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'Plan limit reached in shadow mode.',
            ['workspace_id' => $workspaceId->toRfc4122(), 'plan' => 'free', 'limit' => 3, 'used' => 3],
        );

        (new SwitchablePlanLimits($this->refusingLimits(), LimitMode::SHADOW, $logger))->ensureHasPlaceForTheInvited($workspaceId, members: 3);
    }

    #[Test]
    public function shadowShouldRecordNothingWhenTheRulesPass(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        (new SwitchablePlanLimits($this->createStub(PlanLimits::class), LimitMode::SHADOW, $logger))->ensureCanCreateTeamWorkspace([]);
    }

    #[Test]
    public function onShouldRefuse(): void
    {
        $this->expectException(PlanLimitExceededException::class);

        (new SwitchablePlanLimits($this->refusingLimits(), LimitMode::ON, $this->createStub(LoggerInterface::class)))->ensureCanCreateTeamWorkspace([Uuid::v7()]);
    }

    #[Test]
    public function offShouldGiveNoMeetingLimitsWithoutAskingTheRules(): void
    {
        $limits = $this->createMock(PlanLimits::class);
        $limits->expects(self::never())->method('findMeetingLimits');

        self::assertNull((new SwitchablePlanLimits($limits, LimitMode::OFF, $this->createStub(LoggerInterface::class)))->findMeetingLimits(Uuid::v7()));
    }

    #[Test]
    #[TestWith([LimitMode::SHADOW])]
    #[TestWith([LimitMode::ON])]
    public function shadowAndOnShouldGiveTheMeetingLimitsOfTheRules(LimitMode $mode): void
    {
        $meetingLimits = new MeetingLimits(participants: 10, minutes: 120);
        $limits = $this->createStub(PlanLimits::class);
        $limits->method('findMeetingLimits')->willReturn($meetingLimits);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        self::assertSame($meetingLimits, (new SwitchablePlanLimits($limits, $mode, $logger))->findMeetingLimits(Uuid::v7()));
    }
}
