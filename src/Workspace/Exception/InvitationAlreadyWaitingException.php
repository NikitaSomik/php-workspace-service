<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ClientFacingException;

final class InvitationAlreadyWaitingException extends \DomainException implements ClientFacingException
{
    public function __construct()
    {
        parent::__construct('This email already has an invitation to the workspace.');
    }
}
