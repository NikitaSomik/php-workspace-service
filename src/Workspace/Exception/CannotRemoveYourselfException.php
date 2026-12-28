<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

final class CannotRemoveYourselfException extends \DomainException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('A member is removed by someone else; to stop being a member, leave the workspace.');
    }

    public function errorCode(): string
    {
        return 'cannot_remove_yourself';
    }

    public function errorTitle(): string
    {
        return 'Cannot remove yourself';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
