<?php

declare(strict_types=1);

namespace App\Workspace\Listener\AuditLog;

use App\AuditLog\Enum\AuditLogAction;
use App\AuditLog\Enum\AuditLogEntityType;
use App\AuditLog\Service\AuditLogLogger;
use App\Workspace\Event\InvitationSentAgain;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
final readonly class LogInvitationSentAgain
{
    public function __construct(
        private AuditLogLogger $auditLogLogger,
    ) {
    }

    public function __invoke(InvitationSentAgain $event): void
    {
        $this->auditLogLogger->log(
            entityType: AuditLogEntityType::WORKSPACE,
            entityId: $event->workspaceId,
            actorId: $event->actorId,
            action: AuditLogAction::UPDATED,
            message: sprintf('Sent invitation %s to workspace "%s" again', $event->invitationId, $event->workspaceName),
            attributeChanges: [
                'old' => ['invitation' => ['id' => $event->invitationId, 'expires_at' => $event->previousExpiresAt->format(\DateTimeInterface::ATOM)]],
                'new' => ['invitation' => ['id' => $event->invitationId, 'expires_at' => $event->expiresAt->format(\DateTimeInterface::ATOM)]],
            ],
        );
    }
}
