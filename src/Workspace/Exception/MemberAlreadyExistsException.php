<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

final class MemberAlreadyExistsException extends \DomainException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('This user is already a member of the workspace.');
    }

    public function errorCode(): string
    {
        return 'already_member';
    }

    public function errorTitle(): string
    {
        return 'Already a member';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
