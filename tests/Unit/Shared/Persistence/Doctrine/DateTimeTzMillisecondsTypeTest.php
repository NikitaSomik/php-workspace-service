<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Persistence\Doctrine;

use App\Shared\Persistence\Doctrine\DateTimeTzMillisecondsType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DateTimeTzMillisecondsTypeTest extends TestCase
{
    #[Test]
    public function momentShouldBeWrittenWithItsMilliseconds(): void
    {
        $written = new DateTimeTzMillisecondsType()->convertToDatabaseValue(new \DateTimeImmutable('2026-12-01T10:00:03.320Z'), new PostgreSQLPlatform());

        self::assertSame('2026-12-01 10:00:03.320+0000', $written);
    }

    #[Test]
    public function valueThatIsNotAMomentShouldBeRefused(): void
    {
        $this->expectException(InvalidType::class);

        new DateTimeTzMillisecondsType()->convertToDatabaseValue('2026-12-01T10:00:03.320Z', new PostgreSQLPlatform());
    }
}
