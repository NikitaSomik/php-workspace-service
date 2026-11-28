<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Auth\Contract\UserRegistered;

final class FailOnUserRegistered
{
    private bool $enabled = false;

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function __invoke(UserRegistered $event): void
    {
        if (!$this->enabled) {
            return;
        }

        throw new \RuntimeException('Simulated failure of a UserRegistered listener.');
    }
}
