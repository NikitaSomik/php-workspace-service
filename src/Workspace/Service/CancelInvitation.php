<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Entity\Workspace;
use App\Workspace\Event\InvitationCancelled;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CancelInvitation
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private InvitationRepository $invitations,
    ) {
    }

    public function handle(Workspace $workspace, Uuid $invitationId, int $actorId): void
    {
        $this->em->wrapInTransaction(function () use ($workspace, $invitationId, $actorId): void {
            // The invitation is read after the lock, so that of two requests ending it only one does.
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            $invitation = $this->invitations->findInWorkspaceLockingIt($workspace->getId(), $invitationId);

            if (null === $invitation) {
                throw new InvitationNotFoundException();
            }

            $invitation->cancel($this->clock->now());

            $this->eventDispatcher->dispatch(new InvitationCancelled(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                role: $invitation->getRole(),
                actorId: $actorId,
            ));
        });
    }
}
