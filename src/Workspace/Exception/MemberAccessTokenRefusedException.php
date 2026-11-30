<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

final class MemberAccessTokenRefusedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Member access token refused.');
    }
}
