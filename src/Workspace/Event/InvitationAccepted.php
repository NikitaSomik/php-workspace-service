<?php

declare(strict_types=1);

namespace App\Workspace\Event;

use App\Workspace\Enum\WorkspaceRole;

/** The person joined the workspace themselves; one whom an owner adds is a MemberAdded. */
final readonly class InvitationAccepted
{
    public function __construct(
        public string $workspaceId,
        public string $workspaceName,
        public string $invitationId,
        public int $userId,
        public WorkspaceRole $role,
    ) {
    }
}
