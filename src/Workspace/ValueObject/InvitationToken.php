<?php

declare(strict_types=1);

namespace App\Workspace\ValueObject;

/**
 * The secret in an invitation's link. Only its SHA-256 is stored: a fast hash is enough for
 * 256 bits of randomness, and it keeps the lookup indexable.
 */
final readonly class InvitationToken
{
    private function __construct(
        #[\SensitiveParameter]
        public string $value,
    ) {
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(32)));
    }

    public static function fromPlain(#[\SensitiveParameter] string $token): self
    {
        return new self($token);
    }

    public function hash(): string
    {
        return hash('sha256', $this->value);
    }
}
