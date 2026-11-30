<?php

declare(strict_types=1);

namespace App\Auth\Contract;

interface AccessTokens
{
    /**
     * Null for a token that is not live: badly signed, signed with another algorithm, expired,
     * logged out, or without the id a logout blocks it by.
     */
    public function findUserIdOfLiveToken(string $accessToken): ?int;
}
