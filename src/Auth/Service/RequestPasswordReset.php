<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Contract\PasswordResetRequested;
use App\Auth\Contract\UserDirectory;
use App\Shared\Messaging\EventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** Returns nothing in any case, so that no caller can tell whether the email has an account (ADR 0061). */
#[WithMonologChannel('security')]
final readonly class RequestPasswordReset
{
    public function __construct(
        private UserDirectory $users,
        private RateLimiterFactoryInterface $passwordResetEmailsLimiter,
        private EntityManagerInterface $em,
        private EventPublisher $eventPublisher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(string $email): void
    {
        $userId = $this->users->findIdByEmail($email);

        if (null === $userId) {
            return;
        }

        if (!$this->passwordResetEmailsLimiter->create((string) $userId)->consume()->isAccepted()) {
            $this->logger->warning('Password reset email withheld.', ['user_id' => $userId]);

            return;
        }

        $this->em->wrapInTransaction(fn () => $this->eventPublisher->publish(new PasswordResetRequested(userId: $userId, requestedAt: $this->clock->now())));
    }
}
