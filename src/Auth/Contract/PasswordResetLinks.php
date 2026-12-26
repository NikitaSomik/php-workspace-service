<?php

declare(strict_types=1);

namespace App\Auth\Contract;

interface PasswordResetLinks
{
    /**
     * Gives the user a new link; the previous one stops working.
     *
     * @return IssuedPasswordResetLink|null null when the link asked for then would have expired by now
     */
    public function replaceLinkOf(int $userId, \DateTimeImmutable $requestedAt): ?IssuedPasswordResetLink;
}
