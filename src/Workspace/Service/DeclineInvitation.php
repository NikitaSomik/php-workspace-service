<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Event\InvitationDeclined;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\ValueObject\InvitationToken;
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
            $invitation = $this->invitations->findByLinkLockingItsWorkspace($token);

            if (null === $invitation) {
                throw new InvitationNotFoundException();
            }

            $invitation->decline($this->clock->now());
            $workspace = $invitation->getWorkspace();

            $this->eventDispatcher->dispatch(new InvitationDeclined(
                workspaceId: $workspace->getId()->toRfc4122(),
                workspaceName: $workspace->getName(),
                invitationId: $invitation->getId()->toRfc4122(),
                role: $invitation->getRole(),
            ));
        });
    }
}
