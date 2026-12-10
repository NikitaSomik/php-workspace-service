<?php

declare(strict_types=1);

namespace App\Shared\Contract;

/**
 * A change a module announces to the other modules through EventPublisher; it goes to async,
 * and only there (ADR 0049).
 */
interface Fact
{
}
