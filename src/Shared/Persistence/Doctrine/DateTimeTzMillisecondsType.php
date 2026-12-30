<?php

declare(strict_types=1);

namespace App\Shared\Persistence\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidType;

/**
 * Doctrine's own type drops the fraction of a second and declares TIMESTAMP(0). The declaration is
 * left as it is, because schema comparison reads every timestamptz column as that one; a column of
 * this type states its precision in columnDefinition.
 */
final class DateTimeTzMillisecondsType extends DateTimeTzImmutableType
{
    public const string NAME = 'datetimetz_milliseconds';

    #[\Override]
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof \DateTimeImmutable) {
            throw InvalidType::new($value, self::class, ['null', \DateTimeImmutable::class]);
        }

        return $value->format('Y-m-d H:i:s.vO');
    }

    #[\Override]
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value) : parent::convertToPHPValue($value, $platform);
    }
}
