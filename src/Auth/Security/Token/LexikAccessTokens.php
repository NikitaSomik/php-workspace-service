<?php

declare(strict_types=1);

namespace App\Auth\Security\Token;

use App\Auth\Contract\AccessTokens;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\BlockedTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

final readonly class LexikAccessTokens implements AccessTokens
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
        private BlockedTokenManagerInterface $blockedTokens,
    ) {
    }

    public function findUserIdOfLiveToken(#[\SensitiveParameter] string $accessToken): ?int
    {
        try {
            $payload = $this->jwtManager->parse($accessToken);
        } catch (JWTDecodeFailureException) {
            return null;
        }

        // Lexik lets a token without "jti" pass its blocklist; a logout could never block it.
        if (!isset($payload['jti'], $payload['exp']) || !is_string($payload['jti'])) {
            return null;
        }

        if ($this->blockedTokens->has($payload)) {
            return null;
        }

        $userId = $payload[$this->jwtManager->getUserIdClaim()] ?? null;
        if (!is_string($userId) || !ctype_digit($userId)) {
            return null;
        }

        return (int) $userId;
    }
}
