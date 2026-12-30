<?php

declare(strict_types=1);

namespace App\Tests\Unit\Task\ValueObject;

use App\Task\ValueObject\TaskOrigin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

final class TaskOriginTest extends TestCase
{
    #[Test]
    public function originShouldKeepItsMomentInUtc(): void
    {
        $origin = new TaskOrigin(Uuid::v7(), userId: 8, saidAt: new \DateTimeImmutable('2026-12-01T12:00:03.320+02:00'));

        self::assertSame('2026-12-01T10:00:03.320+00:00', $origin->saidAt->format(\DateTimeInterface::RFC3339_EXTENDED));
    }
}
