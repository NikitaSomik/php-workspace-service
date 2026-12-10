<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class FlushCounter
{
    private int $flushes = 0;

    public function onFlush(): void
    {
        ++$this->flushes;
    }

    public function flushes(): int
    {
        return $this->flushes;
    }
}
