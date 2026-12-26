<?php

declare(strict_types=1);

namespace App\Workspace\Contract;

use App\Shared\Contract\Fact;
use Symfony\Component\Uid\Uuid;

/** Carries no link: a readable secret would lie in the outbox and the queue (ADR 0057). */
final readonly class InvitationSent implements Fact
{
    public function __construct(
        public Uuid $invitationId,
        public Uuid $workspaceId,
        public int $actorId,
    ) {
    }
}
