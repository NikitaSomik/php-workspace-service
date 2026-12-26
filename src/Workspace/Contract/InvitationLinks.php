<?php

declare(strict_types=1);

namespace App\Workspace\Contract;

use Symfony\Component\Uid\Uuid;

interface InvitationLinks
{
    /**
     * Gives a waiting invitation a new link; the previous one stops working.
     *
     * @return InvitationLink|null null when the invitation is gone or no longer waits
     */
    public function replaceLinkOf(Uuid $invitationId): ?InvitationLink;
}
