<?php

declare(strict_types=1);

namespace App\Workspace\Event;

use App\Workspace\Enum\WorkspaceRole;

final readonly class InvitationCancelled
{
    public function __construct(
        public string $workspaceId,
        public string $workspaceName,
        public string $invitationId,
        public WorkspaceRole $role,
        public int $actorId,
    ) {
    }
}
