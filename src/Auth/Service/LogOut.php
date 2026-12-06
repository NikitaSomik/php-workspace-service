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
     * in, and tells the services to forget the access token if it is still live.
     */
    public function handle(
        #[\SensitiveParameter] ?string $plainRefreshToken,
        #[\SensitiveParameter] ?string $accessToken,
    ): void {
        $accessTokenId = null;
        if (null !== $accessToken) {
            $accessTokenId = $this->accessTokens->findIdOfLiveToken($accessToken);
        }

        if (null === $plainRefreshToken && null === $accessTokenId) {
            return;
        }

        $this->em->wrapInTransaction(function () use ($plainRefreshToken, $accessTokenId): void {
            if (null !== $plainRefreshToken) {
                $this->revokeSessionOf($plainRefreshToken);
            }

            if (null !== $accessTokenId) {
                $this->events->publish(new LoggedOut($accessTokenId));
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
