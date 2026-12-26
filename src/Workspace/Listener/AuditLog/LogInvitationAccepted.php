<?php

declare(strict_types=1);

namespace App\Workspace\Listener\AuditLog;

use App\AuditLog\Enum\AuditLogAction;
use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Service\AuditLogLogger;
use App\Workspace\Event\InvitationAccepted;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class LogInvitationAccepted
{
    public function __construct(
        private AuditLogLogger $auditLogLogger,
    ) {
    }

    public function __invoke(InvitationAccepted $event): void
    {
        $this->auditLogLogger->log(
            entityType: AuditLogEntityType::WORKSPACE,
            entityId: $event->workspaceId,
            actorId: $event->userId,
            action: AuditLogAction::UPDATED,
            message: sprintf('User %d joined workspace "%s" as %s by invitation %s', $event->userId, $event->workspaceName, $event->role->value, $event->invitationId),
            attributeChanges: [
                'old' => ['invitation' => ['id' => $event->invitationId, 'role' => $event->role->value], 'member' => null],
                'new' => ['invitation' => null, 'member' => ['user_id' => $event->userId, 'role' => $event->role->value]],
            ],
        );
    }
}
