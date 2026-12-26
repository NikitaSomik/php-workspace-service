<?php

declare(strict_types=1);

namespace App\Workspace\Contract;

use Symfony\Component\Uid\Uuid;

/** What a plan allows a workspace. Whoever sells the plans refuses by throwing, and says why. */
interface PlanLimits
{
    /** A place is taken by a member or held by an invitation that waits. */
    public function ensureHasFreePlace(Uuid $workspaceId, int $members, int $invitations): void;

    /**
     * For someone invited, whose place an invitation has held: only members count. The refusal is
     * worded for them and does not name the plan.
     */
    public function ensureHasPlaceForTheInvited(Uuid $workspaceId, int $members): void;

    /** @param list<Uuid> $ownedTeamWorkspaceIds */
    public function ensureCanCreateTeamWorkspace(array $ownedTeamWorkspaceIds): void;

    /** @return MeetingLimits|null null while a plan does not bound meetings */
    public function findMeetingLimits(Uuid $workspaceId): ?MeetingLimits;
}
