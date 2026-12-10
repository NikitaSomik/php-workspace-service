<?php

declare(strict_types=1);

namespace App\Shared\Contract;

/**
 * A message for Meet and Transcript, published through EventPublisher; it goes to
 * access_signals, and only there (ADR 0046, 0049).
 */
interface Signal
{
}
