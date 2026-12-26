<?php

declare(strict_types=1);

namespace App\Workspace\Service;

use App\Workspace\Entity\Invitation;
use App\Workspace\Exception\UnansweredInvitationsException;
use App\Workspace\Repository\InvitationRepository;

/** Guards mailboxes from a sender few people answer. Takes no lock: requests at once may pass it by a few (ADR 0059). */
final readonly class UnansweredInvitationsLimit
{
    private const int ALLOWED = 100;
    private const string PERIOD = '24 hours';

    public function __construct(
        private InvitationRepository $invitations,
    ) {
    }

    public function ensureMaySend(Invitation $invitation, int $senderId, \DateTimeImmutable $now): void
    {
        // Newest first: once the last one within the limit leaves the period, there is room for another.
        $lastAllowed = $this->invitations->findUnansweredSentBy(
            $senderId,
            since: $now->modify('-'.self::PERIOD),
            except: $invitation->getId(),
            position: self::ALLOWED,
        );

        if (null !== $lastAllowed) {
            throw UnansweredInvitationsException::until($lastAllowed->getLastMessageAt()->modify(self::PERIOD), $now);
        }
    }
}
