<?php

declare(strict_types=1);

namespace App\Tests\Unit\Billing;

use App\Billing\Enum\Plan;
use App\Billing\Exception\PlanLimitExceededException;
use App\Billing\Query\WorkspacePlans;
use App\Billing\Service\WorkspacePlanLimits;
use App\Workspace\Contract\MeetingLimits;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class WorkspacePlanLimitsTest extends TestCase
{
    private function limits(): WorkspacePlanLimits
    {
        $plans = $this->createStub(WorkspacePlans::class);
        $plans->method('planOf')->willReturn(Plan::FREE);
        $plans->method('countOnFree')->willReturn(1);

        return new WorkspacePlanLimits($plans);
    }

    #[Test]
    #[TestWith([2, 0])]
    #[TestWith([1, 1])]
    public function aFreePlaceShouldPass(int $members, int $invitations): void
    {
        $this->expectNotToPerformAssertions();

        $this->limits()->ensureHasFreePlace(Uuid::v7(), members: $members, invitations: $invitations);
    }

    #[Test]
    #[TestWith([3, 0])]
    #[TestWith([2, 1])]
    #[TestWith([1, 4])]
    public function placesAllTakenByMembersAndInvitationsShouldBeRefused(int $members, int $invitations): void
    {
        $this->expectException(PlanLimitExceededException::class);

        $this->limits()->ensureHasFreePlace(Uuid::v7(), members: $members, invitations: $invitations);
    }

    #[Test]
    public function anInvitedPersonShouldGetTheLastPlace(): void
    {
        $this->expectNotToPerformAssertions();

        $this->limits()->ensureHasPlaceForTheInvited(Uuid::v7(), members: 2);
    }

    #[Test]
    #[TestWith([3])]
    #[TestWith([4])]
    public function anInvitedPersonShouldBeRefusedWhenMembersFillThePlan(int $members): void
    {
        $this->expectException(PlanLimitExceededException::class);

        $this->limits()->ensureHasPlaceForTheInvited(Uuid::v7(), members: $members);
    }

    #[Test]
    public function aSecondTeamWorkspaceOnFreeShouldBeRefused(): void
    {
        $this->expectException(PlanLimitExceededException::class);

        $this->limits()->ensureCanCreateTeamWorkspace([Uuid::v7()]);
    }

    #[Test]
    #[TestWith([Plan::FREE, 3, 40])]
    #[TestWith([Plan::TEAM, 10, 120])]
    #[TestWith([Plan::BUSINESS, 50, 240])]
    public function aMeetingShouldHoldThePlansMembersAndLastItsMinutes(Plan $plan, int $participants, int $minutes): void
    {
        $plans = $this->createStub(WorkspacePlans::class);
        $plans->method('planOf')->willReturn($plan);

        $limits = (new WorkspacePlanLimits($plans))->findMeetingLimits(Uuid::v7());

        self::assertEquals(new MeetingLimits(participants: $participants, minutes: $minutes), $limits);
    }
}
