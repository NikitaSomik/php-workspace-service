<?php

declare(strict_types=1);

namespace App\Workspace\Event;

final readonly class InvitationSentAgain
{
    public function __construct(
        public string $workspaceId,
        public string $workspaceName,
        public string $invitationId,
        public \DateTimeImmutable $previousExpiresAt,
        public \DateTimeImmutable $expiresAt,
        public int $actorId,
    ) {
    }
}
