<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\ValueObject;

use App\Auth\ValueObject\UserName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UserNameTest extends TestCase
{
    #[Test]
    #[DataProvider('names')]
    public function nameShouldLoseOnlyTheSpacesAroundIt(string $given, string $kept): void
    {
        self::assertSame($kept, (new UserName($given))->value);
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'no spaces around' => ['Anna Müller', 'Anna Müller'];
        yield 'spaces around' => ['  Anna Müller  ', 'Anna Müller'];
        yield 'non-breaking spaces around' => ["\u{00A0}Anna Müller\u{00A0}", 'Anna Müller'];
    }
}
