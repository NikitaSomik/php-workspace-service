<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\ValueObject\UserName;
use Symfony\Component\Validator\Constraints as Assert;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class ValidUserName extends Assert\Compound
{
    protected function getConstraints(array $options): array
    {
        return [
            new Assert\Sequentially([
                new Assert\NotBlank(normalizer: 'mb_trim'),
                new Assert\Length(max: UserName::MAX_LENGTH, normalizer: 'mb_trim'),
                // A line break or a change of text direction would let a name forge the text of an email.
                new Assert\Regex(pattern: '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', message: 'This value should not contain line breaks or other control characters.', match: false),
                // The code points left out are Hangul fillers: letters by category that show nothing.
                new Assert\Regex(pattern: '/(?![\x{115F}\x{1160}\x{3164}\x{FFA0}])[\p{L}\p{N}]/u', message: 'This value should contain a letter or a digit.'),
            ]),
        ];
    }
}
