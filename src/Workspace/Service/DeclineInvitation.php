<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Event\InvitationDeclined;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\ValueObject\InvitationToken;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class DeclineInvitation
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
        private InvitationRepository $invitations,
    ) {
    }

    public function handle(InvitationToken $token): void
    {
        $this->em->wrapInTransaction(function () use ($token): void {
            $invitation = $this->invitations->findByLink($token);

            if (null === $invitation) {
                throw new InvitationNotFoundException();
            }

            $workspace = $invitation->getWorkspace();
            $this->em->lock($workspace, LockMode::PESSIMISTIC_WRITE);
            // It was read before the lock, to learn its workspace: it may have ended or got a new link since.
            $this->em->refresh($invitation);

            if (!$invitation->hasLink($token)) {
                throw new InvitationNotFoundException();
            }

            $invitation->decline($this->clock->now());

            $this->eventDispatcher->dispatch(new InvitationDeclined(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                role: $invitation->getRole(),
            ));
        });
    }
}
