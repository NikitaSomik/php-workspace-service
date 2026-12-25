<?php

declare(strict_types=1);

namespace App\Auth\Contract;

final readonly class UserIdentity
{
    public function __construct(
        public string $name,
        public string $email,
    ) {
    }
}
