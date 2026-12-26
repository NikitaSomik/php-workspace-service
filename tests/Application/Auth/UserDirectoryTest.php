<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Auth\Contract\UserDirectory;
use App\Auth\Contract\UserIdentity;
use App\Fixtures\Auth\UserFactory;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class UserDirectoryTest extends KernelTestCase
{
    #[Test]
    public function findNameByIdShouldGiveTheNameOfThatUserAndNullWithoutAnAccount(): void
    {
        $anna = UserFactory::createOne(['name' => 'Anna Müller']);
        $users = static::getContainer()->get(UserDirectory::class);

        self::assertSame('Anna Müller', $users->findNameById($anna->id()));
        self::assertNull($users->findNameById($anna->id() + 1));
    }

    #[Test]
    public function findIdentitiesByIdsShouldGiveOnlyTheUsersAskedForThatExist(): void
    {
        $anna = UserFactory::createOne(['name' => 'Anna Müller', 'email' => 'anna@example.com']);
        $soren = UserFactory::createOne(['name' => 'Søren Dahl', 'email' => 'soren@example.com']);
        $stranger = UserFactory::createOne();
        $withoutAnAccount = $stranger->id() + 1;

        $identities = static::getContainer()->get(UserDirectory::class)->findIdentitiesByIds([$anna->id(), $soren->id(), $withoutAnAccount]);

        self::assertEqualsCanonicalizing([$anna->id(), $soren->id()], array_keys($identities));
        self::assertEquals(new UserIdentity(name: 'Anna Müller', email: 'anna@example.com'), $identities[$anna->id()]);
        self::assertEquals(new UserIdentity(name: 'Søren Dahl', email: 'soren@example.com'), $identities[$soren->id()]);
    }
}
