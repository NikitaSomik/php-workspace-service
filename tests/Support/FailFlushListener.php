<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Fails a change at the flush, after everything inside its transaction has run, and notes
 * what the outbox held at that moment: a test then sees that the fact was written and that
 * the rollback took it.
 */
final readonly class FailFlushListener
{
    public function __construct(
        private FlushFailureToggle $toggle,
        private Connection $connection,
    ) {
    }

    public function onFlush(): void
    {
        if (!$this->toggle->enabled()) {
            return;
        }

        $this->toggle->recordOutboxRowsAtFailure((int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_outbox'));

        throw new \RuntimeException('Simulated failure at the flush.');
    }
}
