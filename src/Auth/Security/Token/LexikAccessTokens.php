<?php

declare(strict_types=1);

namespace App\Auth\Security\Token;

use App\Auth\Contract\AccessTokens;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidPayloadException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\JWTDecodeFailureException;
use Lexik\Bundle\JWTAuthenticationBundle\Services\BlockedTokenManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Checks a token as the firewall does, and announces a rejected one with the same event, so
 * that RejectedAccessTokenListener logs it with its reason and an expired one goes unlogged.
 */
final readonly class LexikAccessTokens implements AccessTokens
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
        private BlockedTokenManagerInterface $blockedTokens,
        private EventDispatcherInterface $dispatcher,
        private RequestStack $requestStack,
    ) {
    }

    public function findUserIdOfLiveToken(#[\SensitiveParameter] string $accessToken): ?int
    {
        $liveToken = $this->findClaimsOfLiveToken($accessToken);
        if (null === $liveToken) {
            return null;
        }

        return $liveToken['userId'];
    }

    /**
     * Blocks a live token, as Lexik's listener does after a logout, and returns the "jti" it
     * blocked; null for a token that is not live, which is left as it is.
     */
    public function blockLiveToken(#[\SensitiveParameter] string $accessToken): ?string
    {
        $liveToken = $this->findClaimsOfLiveToken($accessToken);
        if (null === $liveToken) {
            return null;
        }

        $this->blockedTokens->add($liveToken['payload']);

        return $liveToken['id'];
    }

    /** @return array{id: string, userId: int, payload: array<mixed>}|null */
    private function findClaimsOfLiveToken(string $accessToken): ?array
    {
        try {
            $payload = $this->jwtManager->parse($accessToken);
        } catch (JWTDecodeFailureException $decodeFailure) {
            if (JWTDecodeFailureException::EXPIRED_TOKEN !== $decodeFailure->getReason()) {
                $this->announceRejected(new InvalidTokenException('Invalid JWT Token', 0, $decodeFailure));
            }

            return null;
        }

        // Lexik lets a token without "jti" through its blocklist; a logout could never block it.
        if (!isset($payload['jti']) || !is_string($payload['jti'])) {
            $this->announceRejected(new InvalidPayloadException('jti'));

            return null;
        }

        if ($this->blockedTokens->has($payload)) {
            // The message RejectedAccessTokenListener reads as "revoked", as Lexik's own listener throws it.
            $this->announceRejected(new InvalidTokenException('JWT blocked'));

            return null;
        }

        $userIdClaim = $this->jwtManager->getUserIdClaim();
        $userId = $payload[$userIdClaim] ?? null;
        if (!is_string($userId) || !ctype_digit($userId)) {
            $this->announceRejected(new InvalidPayloadException($userIdClaim));

            return null;
        }

        return ['id' => $payload['jti'], 'userId' => (int) $userId, 'payload' => $payload];
    }

    private function announceRejected(AuthenticationException $rejection): void
    {
        $this->dispatcher->dispatch(
            new JWTInvalidEvent($rejection, null, $this->requestStack->getCurrentRequest()),
            Events::JWT_INVALID,
        );
    }
}
