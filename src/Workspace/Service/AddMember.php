<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Auth\Contract\UserDirectory;
use App\Workspace\Contract\PlanLimits;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Membership;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Event\MemberAdded;
use App\Workspace\Exception\MemberAlreadyExistsException;
use App\Workspace\Exception\UserNotRegisteredException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\Repository\WorkspaceRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class AddMember
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private UserDirectory $users,
        private WorkspaceRepository $workspaces,
        private InvitationRepository $invitations,
        private PlanLimits $planLimits,
    ) {
    }

    public function handle(Workspace $workspace, string $email, WorkspaceRole $role, int $actorId): Membership
    {
        $userId = $this->users->findIdByEmail($email);

        if (null === $userId) {
            throw new UserNotRegisteredException();
        }

        try {
            return $this->em->wrapInTransaction(function () use ($workspace, $email, $userId, $role, $actorId): Membership {
                // Two additions racing for the last place take turns here, and the second counts the first.
                $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
                $now = $this->clock->now();
                $membership = $workspace->addMember($userId, $role, $now);

                $invitation = $this->findWaitingInvitationOrEndExpired($workspace, $email, $now);

                if (null === $invitation) {
                    $invitationsBefore = $this->invitations->countWaiting($workspace->getId(), $now);
                } else {
                    // Someone invited has held a place already: the other invitations do not count against them.
                    $invitation->accept($now);
                    $invitationsBefore = 0;
                }

                // After the addition: someone already here stays a conflict, and a refusal rolls it back.
                $this->planLimits->ensureHasFreePlace(
                    $workspace->getId(),
                    members: $this->workspaces->countMembers($workspace->getId()),
                    invitations: $invitationsBefore,
                );

                $this->eventDispatcher->dispatch(new MemberAdded(
                    workspaceId: $workspace->getId()->toRfc4122(),
                    workspaceName: $workspace->getName(),
                    userId: $userId,
                    role: $role,
                    actorId: $actorId,
                ));

                return $membership;
            });
        } catch (UniqueConstraintViolationException) {
            throw new MemberAlreadyExistsException();
        }
    }

    /** An expired one is ended, or it could be sent again to a member. */
    private function findWaitingInvitationOrEndExpired(Workspace $workspace, string $email, \DateTimeImmutable $now): ?Invitation
    {
        $invitation = $this->invitations->findNotEnded($workspace->getId(), $email);

        if (null === $invitation) {
            return null;
        }

        if (InvitationStatus::EXPIRED === $invitation->statusAt($now)) {
            $invitation->endExpired($now);

            return null;
        }

        return $invitation;
    }
}
