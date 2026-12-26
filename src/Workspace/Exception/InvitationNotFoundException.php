<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ClientFacingException;

final class InvitationNotFoundException extends \DomainException implements ClientFacingException
{
    public function __construct()
    {
        parent::__construct('There is no such invitation waiting for an answer.');
    }
}
