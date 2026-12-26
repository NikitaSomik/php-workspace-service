<?php

declare(strict_types=1);

namespace App\Auth\Repository;

use App\Auth\Contract\UserDirectory;
use App\Auth\Contract\UserIdentity;
use App\Auth\Entity\User;
use App\Auth\ValueObject\Email;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements UserLoaderInterface, PasswordUpgraderInterface, UserDirectory
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    public function loadUserByIdentifier(string $email): ?UserInterface
    {
        return $this->findOneBy(['email' => (new Email($email))->value]);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        // Only over the hash that was checked: a password replaced meanwhile must not be undone.
        $this->createQueryBuilder('u')
            ->update()
            ->set('u.password', ':renewedHash')
            ->set('u.updatedAt', ':now')
            ->where('u.id = :id')
            ->andWhere('u.password = :checkedHash')
            ->setParameter('renewedHash', $newHashedPassword)
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->setParameter('id', $user->id())
            ->setParameter('checkedHash', $user->getPassword())
            ->getQuery()
            ->execute();
    }

    public function findIdByEmail(string $email): ?int
    {
        $user = $this->findOneBy(['email' => (new Email($email))->value]);

        return null === $user ? null : $user->id();
    }

    public function findEmailById(int $id): ?string
    {
        return $this->find($id)?->getEmail();
    }

    public function findIdentitiesByIds(array $ids): array
    {
        $identities = [];

        foreach ($this->findBy(['id' => $ids]) as $user) {
            $identities[$user->id()] = new UserIdentity(name: $user->getName(), email: $user->getEmail());
        }

        return $identities;
    }
}
