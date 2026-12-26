<?php

declare(strict_types=1);

namespace App\Workspace\Contract;

/**
 * A link just created, with what its email says. Only the hash of the token is stored, so this is
 * the one moment it is known.
 */
final readonly class InvitationLink
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
        public string $email,
        public string $workspaceName,
        /** Null when the inviter's account is gone. */
        public ?string $inviterName,
        public string $role,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
