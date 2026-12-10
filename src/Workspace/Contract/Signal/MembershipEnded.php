<?php

declare(strict_types=1);

namespace App\Workspace\Contract\Signal;

use App\Shared\Contract\Signal;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Uid\Uuid;

/**
 * Tells Meet and Transcript to forget what they keep for this member in this workspace; its
 * body is the contract in docs/messages (ADR 0046).
 */
#[AsMessage(serializedTypeName: 'workspace.membership_ended')]
final readonly class MembershipEnded implements Signal
{
    public function __construct(
        #[SerializedName('workspace_id')]
        public Uuid $workspaceId,
        #[SerializedName('user_id')]
        public int $userId,
    ) {
    }
}
