<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Contract\Signal\LoggedOut;
use App\Auth\RefreshToken\RefreshTokenHash;
use App\Auth\Repository\RefreshTokenRepository;
use App\Auth\Security\Token\LexikAccessTokens;
use App\Shared\Messaging\EventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class LogOut
{
    public function __construct(
        private RefreshTokenRepository $refreshTokenRepository,
        private LexikAccessTokens $accessTokens,
        private EventPublisher $events,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Ends the session the refresh token belongs to, the user's other devices staying signed
     * in, blocks the access token if it is still live, and tells the services to forget it.
     *
     * The token is blocked before its signal is written: a service that forgets it asks the
     * monolith again with it (ADR 0045), and must be refused.
     */
    public function handle(
        #[\SensitiveParameter] ?string $plainRefreshToken,
        #[\SensitiveParameter] ?string $accessToken,
    ): void {
        $blockedTokenId = null;
        if (null !== $accessToken) {
            $blockedTokenId = $this->accessTokens->blockLiveToken($accessToken);
        }

        if (null === $plainRefreshToken && null === $blockedTokenId) {
            return;
        }

        $this->em->wrapInTransaction(function () use ($plainRefreshToken, $blockedTokenId): void {
            if (null !== $plainRefreshToken) {
                $this->revokeSessionOf($plainRefreshToken);
            }

            if (null !== $blockedTokenId) {
                $this->events->publish(new LoggedOut($blockedTokenId));
            }
        });
    }

    private function revokeSessionOf(string $plainRefreshToken): void
    {
        $now = $this->clock->now();
        $refreshToken = $this->refreshTokenRepository->findValidByToken(RefreshTokenHash::fromPlain($plainRefreshToken), $now);

        if (null === $refreshToken) {
            return;
        }

        $refreshToken->getFamily()->revoke($now);
    }
}
