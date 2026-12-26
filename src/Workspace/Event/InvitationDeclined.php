<?php

declare(strict_types=1);

namespace App\Workspace\Event;

use App\Workspace\Enum\WorkspaceRole;

/** Names no actor: whoever holds the link declines, and needs no account for it. */
final readonly class InvitationDeclined
{
    public function __construct(
        public string $workspaceId,
        public string $workspaceName,
        public string $invitationId,
        public WorkspaceRole $role,
    ) {
    }
}
