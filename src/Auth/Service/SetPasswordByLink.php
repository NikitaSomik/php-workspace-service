<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Contract\PasswordChanged;
use App\Auth\Exception\PasswordResetLinkNotFoundException;
use App\Auth\Repository\PasswordResetLinkRepository;
use App\Auth\Repository\RefreshTokenFamilyRepository;
use App\Auth\ValueObject\PasswordResetToken;
use App\Shared\Messaging\EventPublisher;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Attribute\WithMonologChannel;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** Spends the link and ends every session of its user (ADR 0061). */
#[WithMonologChannel('security')]
final readonly class SetPasswordByLink
{
    public function __construct(
        private PasswordResetLinkRepository $links,
        private RefreshTokenFamilyRepository $sessions,
        private UserPasswordHasherInterface $passwordHasher,
        private RateLimiterFactoryInterface $passwordResetEmailsLimiter,
        private EntityManagerInterface $em,
        private EventPublisher $eventPublisher,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(PasswordResetToken $token, #[\SensitiveParameter] string $password): void
    {
        $link = $this->links->findLive($token, $this->clock->now());

        if (null === $link) {
            throw new PasswordResetLinkNotFoundException();
        }

        // Hashing is slow on purpose: not for a link that leads nowhere, and not while rows are locked.
        $user = $link->getUser();
        $newHash = $this->passwordHasher->hashPassword($user, $password);

        $this->em->wrapInTransaction(function () use ($token, $user, $newHash): void {
            $now = $this->clock->now();
            $link = $this->links->lockLive($token, $now);

            if (null === $link) {
                throw new PasswordResetLinkNotFoundException();
            }

            $this->em->remove($link);
            $this->sessions->revokeAllOf($user->id(), $now);
            $user->setPassword($newHash);
            $this->eventPublisher->publish(new PasswordChanged($user->id()));
        });

        // Whoever learns from the next letter that a thief did this must get a link of their own at once.
        $this->passwordResetEmailsLimiter->create((string) $user->id())->reset();
        $this->logger->warning('Password replaced by a reset link.', ['user_id' => $user->id()]);
    }
}
