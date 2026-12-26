<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use App\Auth\Entity\PasswordResetLink;
use App\Auth\ValueObject\PasswordResetToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PasswordResetLink>
 */
class PasswordResetLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PasswordResetLink::class);
    }

    /**
     * One statement, so that two workers sending a user's first links at once do not collide, and
     * the one that waits for the other compares with the link that the other has saved.
     *
     * @return bool false when the user has a link that lives longer: it was asked for later
     */
    public function replaceLinkUnlessNewer(int $userId, PasswordResetToken $token, \DateTimeImmutable $expiresAt): bool
    {
        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO password_reset_links (user_id, token_hash, expires_at) VALUES (:user, :hash, :expiresAt)
             ON CONFLICT (user_id) DO UPDATE SET token_hash = EXCLUDED.token_hash, expires_at = EXCLUDED.expires_at
             WHERE password_reset_links.expires_at <= EXCLUDED.expires_at',
            ['user' => $userId, 'hash' => $token->hash(), 'expiresAt' => $expiresAt],
            ['expiresAt' => Types::DATETIMETZ_IMMUTABLE],
        );
    }
}
