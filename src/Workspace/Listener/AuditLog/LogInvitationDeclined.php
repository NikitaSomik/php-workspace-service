<?php

declare(strict_types=1);

namespace App\Workspace\Listener\AuditLog;

use App\AuditLog\Enum\AuditLogAction;
use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Service\AuditLogLogger;
use App\Workspace\Event\InvitationDeclined;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class LogInvitationDeclined
{
    public function __construct(
        private AuditLogLogger $auditLogLogger,
    ) {
    }

    public function __invoke(InvitationDeclined $event): void
    {
        $this->auditLogLogger->log(
            entityType: AuditLogEntityType::WORKSPACE,
            entityId: $event->workspaceId,
            actorId: null,
            action: AuditLogAction::UPDATED,
            message: sprintf('Declined invitation %s to workspace "%s"', $event->invitationId, $event->workspaceName),
            attributeChanges: ['old' => ['invitation' => ['id' => $event->invitationId, 'role' => $event->role->value]], 'new' => ['invitation' => null]],
        );
    }
}
