<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Contract\IssuedPasswordResetLink;
use App\Auth\Contract\PasswordResetLinks;
use App\Auth\Repository\PasswordResetLinkRepository;
use App\Auth\ValueObject\PasswordResetToken;
use Psr\Clock\ClockInterface;

final readonly class ReplacePasswordResetLink implements PasswordResetLinks
{
    private const string LIFETIME = '+1 hour';

    public function __construct(
        private PasswordResetLinkRepository $links,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function replaceLinkOf(int $userId, \DateTimeImmutable $requestedAt): ?IssuedPasswordResetLink
    {
        $expiresAt = $requestedAt->modify(self::LIFETIME);

        if ($expiresAt <= $this->clock->now()) {
            return null;
        }

        $token = PasswordResetToken::generate();

        if (!$this->links->replaceLinkUnlessNewer($userId, $token, $expiresAt)) {
            return null;
        }

        return new IssuedPasswordResetLink(token: $token->value, expiresAt: $expiresAt);
    }
}
