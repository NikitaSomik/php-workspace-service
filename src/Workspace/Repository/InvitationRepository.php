<?php

declare(strict_types=1);

namespace App\Workspace\Repository;

use App\Shared\Http\PageQueryDTO;
use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\ValueObject\InvitationToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Invitation>
 */
final class InvitationRepository extends ServiceEntityRepository
{
    private const array LISTED = [InvitationStatus::WAITING, InvitationStatus::DECLINED, InvitationStatus::EXPIRED];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invitation::class);
    }

    /** For changing it: the purge deletes without the workspace's lock, so the invitation is locked as well. */
    public function findInWorkspaceLockingIt(Uuid $workspaceId, Uuid $invitationId): ?Invitation
    {
        /** @var Invitation|null $invitation */
        $invitation = $this->createQueryBuilder('i')
            ->where('i.id = :invitationId')
            ->andWhere('i.workspace = :workspaceId')
            ->setParameter('invitationId', $invitationId, UuidType::NAME)
            ->setParameter('workspaceId', $workspaceId, UuidType::NAME)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $invitation;
    }

    public function findByLink(InvitationToken $token): ?Invitation
    {
        return $this->findOneBy(['linkHash' => $token->hash()]);
    }

    /** For ending it: whoever else is ending it is waited for, and a link already replaced is not found. */
    public function findByLinkLockingItsWorkspace(InvitationToken $token): ?Invitation
    {
        $invitation = $this->findByLink($token);

        if (null === $invitation) {
            return null;
        }

        $this->getEntityManager()->lock($invitation->getWorkspace(), LockMode::PESSIMISTIC_WRITE);
        // It was read before the lock, to learn its workspace: it may have ended or got a new link since.
        $this->getEntityManager()->refresh($invitation);

        return $invitation->hasLink($token) ? $invitation : null;
    }

    public function findLatestOf(Uuid $workspaceId, string $email): ?Invitation
    {
        return $this->findOneBy(['workspace' => $workspaceId, 'email' => mb_strtolower($email)], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }

    /** The one at this position, from 1, among those the user sent last since then that were not accepted, newest first. */
    public function findUnansweredSentBy(int $senderId, \DateTimeImmutable $since, Uuid $except, int $position): ?Invitation
    {
        /** @var Invitation|null $invitation */
        $invitation = $this->createQueryBuilder('i')
            ->where('i.lastSenderId = :senderId')
            ->andWhere('i.lastMessageAt > :since')
            ->andWhere('i.status <> :accepted')
            ->andWhere('i.id <> :except')
            ->orderBy('i.lastMessageAt', 'DESC')
            ->setFirstResult($position - 1)
            ->setMaxResults(1)
            ->setParameter('senderId', $senderId)
            ->setParameter('since', $since, Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('accepted', InvitationStatus::ACCEPTED)
            ->setParameter('except', $except, UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();

        return $invitation;
    }

    /** One without an end was not answered, or ended before the end was stored: its expiry is the date. */
    public function deleteEndedBefore(\DateTimeImmutable $date): int
    {
        return $this->createQueryBuilder('i')
            ->delete()
            ->where('COALESCE(i.endedAt, i.expiresAt) < :date')
            ->setParameter('date', $date, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    public function countWaiting(Uuid $workspaceId, \DateTimeImmutable $now): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.workspace = :workspaceId')
            ->andWhere('i.status = :waiting')
            ->andWhere('i.expiresAt > :now')
            ->setParameter('workspaceId', $workspaceId, UuidType::NAME)
            ->setParameter('waiting', InvitationStatus::WAITING)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * The latest invitation of each email, while it waits or after it was declined or expired.
     *
     * @return list<Invitation>
     */
    public function findForWorkspaceList(Uuid $workspaceId, PageQueryDTO $page): array
    {
        /** @var list<Invitation> $invitations */
        $invitations = $this->latestOfEachEmailListed($workspaceId)
            ->orderBy('i.createdAt', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->setFirstResult(($page->number - 1) * $page->size)
            ->setMaxResults($page->size)
            ->getQuery()
            ->getResult();

        return $invitations;
    }

    public function countForWorkspaceList(Uuid $workspaceId): int
    {
        return (int) $this->latestOfEachEmailListed($workspaceId)
            ->select('COUNT(i.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** One invited again is replaced by its new invitation, whatever became of that one. */
    private function latestOfEachEmailListed(Uuid $workspaceId): QueryBuilder
    {
        $newer = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(Invitation::class, 'n')
            ->where('n.workspace = i.workspace')
            ->andWhere('n.email = i.email')
            ->andWhere('n.createdAt > i.createdAt OR (n.createdAt = i.createdAt AND n.id > i.id)');

        return $this->createQueryBuilder('i')
            ->where('i.workspace = :workspaceId')
            ->andWhere('i.status IN (:listed)')
            ->andWhere(sprintf('NOT EXISTS (%s)', $newer->getDQL()))
            ->setParameter('workspaceId', $workspaceId, UuidType::NAME)
            ->setParameter('listed', self::LISTED);
    }
}
