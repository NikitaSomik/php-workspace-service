<?php

declare(strict_types=1);

namespace App\Auth\Contract;

use App\Shared\Contract\Fact;

final readonly class PasswordChanged implements Fact
{
    public function __construct(
        public int $userId,
    ) {
    }
}
