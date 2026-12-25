<?php

declare(strict_types=1);

namespace App\Auth\Service;

use App\Auth\Entity\User;
use App\Auth\ValueObject\UserName;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RenameUser
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(User $user, string $name): User
    {
        return $this->em->wrapInTransaction(static fn (): User => $user->setName(new UserName($name)));
    }
}
