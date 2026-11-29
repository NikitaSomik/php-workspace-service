<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Fails a change at the flush, after everything inside its transaction has run, so a test can
 * see what a rollback at the end takes with it.
 */
final readonly class FailFlushListener
{
    public function __construct(
        private FlushFailureToggle $toggle,
    ) {
    }

    public function onFlush(): void
    {
        if (!$this->toggle->enabled()) {
            return;
        }

        throw new \RuntimeException('Simulated failure at the flush.');
    }
}
