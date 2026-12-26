<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Auth\Contract\UserDirectory;
use App\Shared\Messaging\EventPublisher;
use App\Workspace\Contract\InvitationSent;
use App\Workspace\Contract\PlanLimits;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Event\InvitationCreated;
use App\Workspace\Exception\InvitationAlreadyWaitingException;
use App\Workspace\Exception\MemberAlreadyExistsException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\Repository\WorkspaceRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class InviteToWorkspace
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private UserDirectory $users,
        private WorkspaceRepository $workspaces,
        private InvitationRepository $invitations,
        private UnansweredInvitationsLimit $unansweredLimit,
        private PlanLimits $planLimits,
        private EventPublisher $eventPublisher,
    ) {
    }

    public function handle(Workspace $workspace, string $email, WorkspaceRole $role, int $inviterId): Invitation
    {
        return $this->em->wrapInTransaction(function () use ($workspace, $email, $role, $inviterId): Invitation {
            // Two invitations take turns here: the second sees the first, for its email and for the last place.
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            $now = $this->clock->now();

            $this->ensureNotAMember($workspace, $email);
            $previous = $this->invitations->findLatestOf($workspace->getId(), $email);

            if (null !== $previous) {
                $this->endExpiredOrRefuseWaiting($previous, $now);
            }

            $invitation = new Invitation(
                id: Uuid::v7(),
                workspace: $workspace,
                email: $email,
                role: $role,
                inviterId: $inviterId,
                createdAt: $now,
            );

            if (null !== $previous) {
                $invitation->takeOverMessageCountOf($previous);
            }

            $this->unansweredLimit->ensureMaySend($invitation, $inviterId, $now);
            $this->planLimits->ensureHasFreePlace(
                $workspace->getId(),
                members: $this->workspaces->countMembers($workspace->getId()),
                invitations: $this->invitations->countWaiting($workspace->getId(), $now),
            );
            $this->em->persist($invitation);

            $this->eventDispatcher->dispatch(new InvitationCreated(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                role: $role,
                actorId: $inviterId,
            ));

            $this->eventPublisher->publish(new InvitationSent(
                invitationId: $invitation->getId(),
                workspaceId: $workspace->getId(),
                actorId: $inviterId,
            ));

            return $invitation;
        });
    }

    private function ensureNotAMember(Workspace $workspace, string $email): void
    {
        $userId = $this->users->findIdByEmail($email);

        // Asked of the database: the members of the workspace may have been read before the lock.
        if (null !== $userId && $this->workspaces->hasMember($workspace->getId(), $userId)) {
            throw new MemberAlreadyExistsException();
        }
    }

    private function endExpiredOrRefuseWaiting(Invitation $previous, \DateTimeImmutable $now): void
    {
        if (InvitationStatus::WAITING === $previous->statusAt($now)) {
            throw new InvitationAlreadyWaitingException();
        }

        if (InvitationStatus::EXPIRED === $previous->statusAt($now)) {
            $previous->endExpired($now);
            // Flush now: Doctrine inserts before it updates, and the index would refuse the new invitation.
            $this->em->flush();
        }
    }
}
