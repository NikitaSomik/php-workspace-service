<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\ValueObject\UserName;
use OpenApi\Attributes as OA;

#[OA\Schema(
    required: ['name'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: UserName::MAX_LENGTH, minLength: 1, example: 'Anna Müller'),
    ]
)]
readonly class RenameUserDTO
{
    public function __construct(
        #[ValidUserName]
        public string $name,
    ) {
    }
}
