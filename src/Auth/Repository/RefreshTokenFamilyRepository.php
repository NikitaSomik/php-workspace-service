<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use App\Auth\Entity\RefreshTokenFamily;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RefreshTokenFamily>
 */
class RefreshTokenFamilyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RefreshTokenFamily::class);
    }

    /** A session being refreshed holds its family: this waits for it, and its new token ends too. */
    public function revokeAllOf(int $userId, \DateTimeImmutable $at): void
    {
        $this->createQueryBuilder('f')
            ->update()
            ->set('f.revokedAt', ':at')
            ->where('f.user = :userId')
            ->andWhere('f.revokedAt IS NULL')
            ->setParameter('at', $at, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute();
    }

    /** Their tokens go with them (ON DELETE CASCADE). */
    public function deleteEnded(\DateTimeImmutable $now): int
    {
        return $this->createQueryBuilder('f')
            ->delete()
            ->where('f.revokedAt IS NOT NULL')
            ->orWhere('f.expiresAt < :now')
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
    }
}
