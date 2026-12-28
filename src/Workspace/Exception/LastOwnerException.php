<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

final class LastOwnerException extends \DomainException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('A workspace must keep at least one owner.');
    }

    public function errorCode(): string
    {
        return 'last_owner';
    }

    public function errorTitle(): string
    {
        return 'Last owner';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
