<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

final class InvitationForAnotherEmailException extends \DomainException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('This invitation was sent to another email. Sign in with the account of that email.');
    }

    public function errorCode(): string
    {
        return 'invitation_for_another_email';
    }

    public function errorTitle(): string
    {
        return 'Invitation for another email';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
