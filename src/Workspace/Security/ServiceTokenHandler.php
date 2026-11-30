<?php

declare(strict_types=1);

namespace App\Workspace\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Tells which service calls the internal endpoints by the token it presents: each service
 * holds a token of its own, so that one can be changed or revoked without the other (ADR 0042).
 */
final readonly class ServiceTokenHandler implements AccessTokenHandlerInterface
{
    /** The users of these names in the `services` provider of security.yaml. */
    private const string MEET = 'meet';
    private const string TRANSCRIPT = 'transcript';

    public function __construct(
        #[Autowire(env: 'MEET_SERVICE_TOKEN')]
        #[\SensitiveParameter]
        private string $meetServiceToken,
        #[Autowire(env: 'TRANSCRIPT_SERVICE_TOKEN')]
        #[\SensitiveParameter]
        private string $transcriptServiceToken,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        if ($this->isPresented(serviceToken: $this->meetServiceToken, accessToken: $accessToken)) {
            return new UserBadge(self::MEET);
        }

        if ($this->isPresented(serviceToken: $this->transcriptServiceToken, accessToken: $accessToken)) {
            return new UserBadge(self::TRANSCRIPT);
        }

        throw new BadCredentialsException();
    }

    private function isPresented(#[\SensitiveParameter] string $serviceToken, #[\SensitiveParameter] string $accessToken): bool
    {
        // An unset token must open nothing: two empty strings are equal too.
        if ('' === $serviceToken) {
            return false;
        }

        return hash_equals($serviceToken, $accessToken);
    }
}
