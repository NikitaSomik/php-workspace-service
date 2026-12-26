<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Auth\Contract\UserDirectory;
use App\Workspace\Contract\InvitationLink;
use App\Workspace\Contract\InvitationLinks;
use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\ValueObject\InvitationToken;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class ReplaceInvitationLink implements InvitationLinks
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private UserDirectory $users,
    ) {
    }

    #[\Override]
    public function replaceLinkOf(Uuid $invitationId): ?InvitationLink
    {
        return $this->em->wrapInTransaction(function () use ($invitationId): ?InvitationLink {
            // Whoever ends the invitation meanwhile waits until its email is sent, holding the
            // workspace. This does not lock the workspace itself: the mail server may be slow, and
            // without such a rival nobody there should wait for it.
            $invitation = $this->em->find(Invitation::class, $invitationId, LockMode::PESSIMISTIC_WRITE);

            if (null === $invitation || InvitationStatus::WAITING !== $invitation->statusAt($this->clock->now())) {
                return null;
            }

            $token = InvitationToken::generate();
            $invitation->replaceLink($token);
            $inviter = $this->users->findIdentitiesByIds([$invitation->getInviterId()])[$invitation->getInviterId()] ?? null;

            return new InvitationLink(
                token: $token->value,
                email: $invitation->getEmail(),
                workspaceName: $invitation->getWorkspace()->getName(),
                inviterName: $inviter?->name,
                role: $invitation->getRole()->value,
                expiresAt: $invitation->getExpiresAt(),
            );
        });
    }
}
