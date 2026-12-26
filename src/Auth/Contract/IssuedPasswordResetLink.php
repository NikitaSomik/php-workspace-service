<?php

declare(strict_types=1);

namespace App\Auth\Contract;

/** Only the hash of the token is stored, so this is the one moment it is known. */
final readonly class IssuedPasswordResetLink
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
