<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

final class InvitationAlreadyWaitingException extends \DomainException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('This email already has an invitation to the workspace.');
    }

    public function errorCode(): string
    {
        return 'already_invited';
    }

    public function errorTitle(): string
    {
        return 'Already invited';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
