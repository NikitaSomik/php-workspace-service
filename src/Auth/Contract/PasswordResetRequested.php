<?php

declare(strict_types=1);

namespace App\Auth\Contract;

use App\Shared\Contract\Fact;

/** Carries no link and no email: both would lie readable in the outbox and the queue (ADR 0061). */
final readonly class PasswordResetRequested implements Fact
{
    public function __construct(
        public int $userId,
        public \DateTimeImmutable $requestedAt,
    ) {
    }
}
