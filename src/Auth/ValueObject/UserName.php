<?php

declare(strict_types=1);

namespace App\Auth\ValueObject;

final readonly class UserName
{
    public const int MAX_LENGTH = 100;

    public string $value;

    public function __construct(string $name)
    {
        $this->value = mb_trim($name);
    }
}
