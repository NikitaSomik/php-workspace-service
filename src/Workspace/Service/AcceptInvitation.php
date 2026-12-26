<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Contract\PlanLimits;
use App\Workspace\Entity\Workspace;
use App\Workspace\Event\InvitationAccepted;
use App\Workspace\Exception\InvitationForAnotherEmailException;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\Repository\WorkspaceRepository;
use App\Workspace\ValueObject\InvitationToken;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class AcceptInvitation
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private WorkspaceRepository $workspaces,
        private InvitationRepository $invitations,
        private PlanLimits $planLimits,
    ) {
    }

    public function handle(InvitationToken $token, int $userId, string $userEmail): Workspace
    {
        return $this->em->wrapInTransaction(function () use ($token, $userId, $userEmail): Workspace {
            $invitation = $this->invitations->findByLinkLockingItsWorkspace($token);

            if (null === $invitation) {
                throw new InvitationNotFoundException();
            }

            // Ended first, so that a link that no longer works answers everyone the same. A refusal
            // below rolls this back, and the invitation goes on waiting.
            $now = $this->clock->now();
            $invitation->accept($now);

            if (!$invitation->isFor($userEmail)) {
                throw new InvitationForAnotherEmailException();
            }

            $workspace = $invitation->getWorkspace();
            $this->planLimits->ensureHasPlaceForTheInvited(
                $workspace->getId(),
                members: $this->workspaces->countMembers($workspace->getId()),
            );
            $workspace->addMember($userId, $invitation->getRole(), $now);

            $this->eventDispatcher->dispatch(new InvitationAccepted(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                userId: $userId,
                role: $invitation->getRole(),
            ));

            return $workspace;
        });
    }
}
