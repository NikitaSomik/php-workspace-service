<?php

declare(strict_types=1);

namespace App\Auth\Contract;

interface PasswordResetLinks
{
    /**
     * Gives the user a new link; the previous one stops working.
     *
     * @return IssuedPasswordResetLink|null null when it is too late for this request: its link would
     *                                      have expired by now, or a later request has been answered
     */
    public function replaceLinkOf(int $userId, \DateTimeImmutable $requestedAt): ?IssuedPasswordResetLink;
}
