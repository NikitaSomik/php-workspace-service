<?php

declare(strict_types=1);

namespace App\Tests\Support;

final class RefusedUserNames
{
    /** @return iterable<string, array{string}> */
    public static function all(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'non-breaking spaces only' => ["\u{00A0}\u{00A0}"];
        yield 'over 100 characters' => [str_repeat('Ü', 101)];
        yield 'a line break inside' => ["Anna\nMüller"];
        yield 'a line break at the end' => ["Anna Müller\n"];
        yield 'a control character' => ["Anna\u{0007}Müller"];
        yield 'a control character of Latin-1' => ["Anna\u{0085}Müller"];
        yield 'a Unicode line separator' => ["Anna\u{2028}Müller"];
        yield 'a Unicode paragraph separator' => ["Anna\u{2029}Müller"];
        yield 'a zero-width space only' => ["\u{200B}"];
        yield 'a Hangul filler only, a letter that shows nothing' => ["\u{3164}"];
        yield 'no letter or digit' => ['...'];
        yield 'an override of the text direction' => ["Anna\u{202E}Müller"];
        yield 'an isolate of the text direction' => ["Anna\u{2066}Müller"];
        yield 'a left-to-right mark' => ["Anna\u{200E}Müller"];
        yield 'a right-to-left mark' => ["Anna\u{200F}Müller"];
        yield 'an Arabic letter mark' => ["Anna\u{061C}Müller"];
    }
}
