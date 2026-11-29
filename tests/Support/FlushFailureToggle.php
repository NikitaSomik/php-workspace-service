<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class FlushFailureToggle
{
    private bool $enabled = false;
    private ?int $outboxRowsAtFailure = null;

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function recordOutboxRowsAtFailure(int $rows): void
    {
        $this->outboxRowsAtFailure = $rows;
    }

    /**
     * What the outbox held when the flush failed, inside the transaction about to roll back.
     */
    public function outboxRowsAtFailure(): ?int
    {
        return $this->outboxRowsAtFailure;
    }
}
