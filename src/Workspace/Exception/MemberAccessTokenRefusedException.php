<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;

/**
 * A code of its own, so that a service tells the member's token refused, which it passes on,
 * from its own service token refused, which it answers with 503.
 */
final class MemberAccessTokenRefusedException extends \RuntimeException implements ActionableException
{
    public function __construct()
    {
        parent::__construct('Member access token refused.');
    }

    public function errorCode(): string
    {
        return 'member_access_token_refused';
    }

    public function errorTitle(): string
    {
        return 'Member access token refused';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
