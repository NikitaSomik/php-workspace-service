<?php

declare(strict_types=1);

namespace App\Workspace\Enum;

enum InvitationStatus: string
{
    case WAITING = 'waiting';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
}
