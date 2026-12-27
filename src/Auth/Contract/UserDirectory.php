<?php

declare(strict_types=1);

namespace App\Auth\Contract;

interface UserDirectory
{
    public function findIdByEmail(string $email): ?int;

    public function findEmailById(int $id): ?string;

    public function findNameById(int $id): ?string;

    /**
     * @param list<int> $ids
     *
     * @return array<int, UserIdentity> by user id; an id without an account has no entry
     */
    public function findIdentitiesByIds(array $ids): array;
}
