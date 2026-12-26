<?php

declare(strict_types=1);

namespace App\Workspace\Enum;

enum InvitationStatus: string
{
    case WAITING = 'waiting';
    case ACCEPTED = 'accepted';
    case DECLINED = 'declined';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
}
