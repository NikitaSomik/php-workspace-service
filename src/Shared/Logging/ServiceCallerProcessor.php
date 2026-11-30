<?php

declare(strict_types=1);

namespace App\Shared\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Names the service behind an internal call, the user of the `services` provider in
 * security.yaml, so that its log says who called without the token it called with.
 */
#[AsMonologProcessor]
final readonly class ServiceCallerProcessor
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        if ($user instanceof InMemoryUser) {
            $record->extra['caller'] = $user->getUserIdentifier();
        }

        return $record;
    }
}
