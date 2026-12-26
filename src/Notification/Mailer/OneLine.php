<?php

declare(strict_types=1);

namespace App\Notification\Mailer;

/** What a user wrote, put on one line: it must not add a line to an email, such as a link of its own. */
final readonly class OneLine
{
    /** Line and paragraph breaks, other control characters, and marks that turn the direction of the text. */
    private const string BREAKS_THE_LINE = '/[\p{Cc}\p{Zl}\p{Zp}\p{Bidi_Control}]+/u';

    public static function of(string $text): string
    {
        return trim(preg_replace(self::BREAKS_THE_LINE, ' ', $text) ?? throw new \LogicException('What a user wrote is valid UTF-8.'));
    }
}
