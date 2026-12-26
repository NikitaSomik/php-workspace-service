<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Shared\Messaging\EventPublisher;
use App\Workspace\Contract\InvitationSent;
use App\Workspace\Contract\PlanLimits;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Event\InvitationSentAgain;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\Repository\WorkspaceRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class SendInvitationAgain
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private WorkspaceRepository $workspaces,
        private InvitationRepository $invitations,
        private UnansweredInvitationsLimit $unansweredLimit,
        private PlanLimits $planLimits,
        private EventPublisher $eventPublisher,
    ) {
    }

    public function handle(Workspace $workspace, Uuid $invitationId, int $senderId): Invitation
    {
        return $this->em->wrapInTransaction(function () use ($workspace, $invitationId, $senderId): Invitation {
            // The invitation is read after the lock: it may have ended meanwhile, or another may take the last place.
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            $invitation = $this->invitations->findInWorkspaceLockingIt($workspace->getId(), $invitationId);

            if (null === $invitation) {
                throw new InvitationNotFoundException();
            }

            $now = $this->clock->now();
            $previousExpiresAt = $invitation->getExpiresAt();
            $heldAPlace = InvitationStatus::WAITING === $invitation->statusAt($now);

            // Sent first, so that one that ended answers 404 whatever the limits say. A refusal below
            // rolls this back.
            $invitation->sendAgain($senderId, $now);
            $this->unansweredLimit->ensureMaySend($invitation, $senderId, $now);

            if (!$heldAPlace) {
                $this->planLimits->ensureHasFreePlace(
                    $workspace->getId(),
                    members: $this->workspaces->countMembers($workspace->getId()),
                    invitations: $this->invitations->countWaiting($workspace->getId(), $now),
                );
            }

            $this->eventDispatcher->dispatch(new InvitationSentAgain(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                previousExpiresAt: $previousExpiresAt,
                expiresAt: $invitation->getExpiresAt(),
                actorId: $senderId,
            ));

            $this->eventPublisher->publish(new InvitationSent(
                invitationId: $invitation->getId(),
                workspaceId: $workspace->getId(),
                actorId: $senderId,
            ));

            return $invitation;
        });
    }
}
