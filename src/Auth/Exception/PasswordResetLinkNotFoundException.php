<?php

declare(strict_types=1);

namespace App\Auth\Exception;

use App\Shared\Http\ClientFacingException;

final class PasswordResetLinkNotFoundException extends \DomainException implements ClientFacingException
{
    public function __construct()
    {
        parent::__construct('The link has expired, was used or was replaced by a newer one.');
    }
}
