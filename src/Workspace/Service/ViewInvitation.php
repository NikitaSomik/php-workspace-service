<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\ValueObject\InvitationToken;
use Psr\Clock\ClockInterface;

final readonly class ViewInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private ClockInterface $clock,
    ) {
    }

    public function handle(InvitationToken $token): Invitation
    {
        $invitation = $this->invitations->findByLink($token);

        if (null === $invitation || InvitationStatus::WAITING !== $invitation->statusAt($this->clock->now())) {
            throw new InvitationNotFoundException();
        }

        return $invitation;
    }
}
