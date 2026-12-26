<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use Symfony\Component\Validator\Constraints as Assert;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class NewPassword extends Assert\Compound
{
    public const int MIN_LENGTH = 8;
    public const int MAX_LENGTH = 100;

    protected function getConstraints(array $options): array
    {
        return [
            new Assert\NotBlank(),
            new Assert\Length(min: self::MIN_LENGTH, max: self::MAX_LENGTH),
            // A lookup that fails lets the password through: signing up, or getting back in, matters more than this check.
            new Assert\NotCompromisedPassword(skipOnError: true),
        ];
    }
}
