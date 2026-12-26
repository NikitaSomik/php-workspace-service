<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\ValueObject\Email;
use App\Auth\ValueObject\UserName;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    required: ['name', 'email', 'password'],
    properties: [
        new OA\Property(property: 'name', type: 'string', maxLength: UserName::MAX_LENGTH, minLength: 1, example: 'Anna Müller'),
        new OA\Property(property: 'email', type: 'string', format: 'email', example: 'user@example.com'),
        new OA\Property(property: 'password', type: 'string', maxLength: NewPassword::MAX_LENGTH, minLength: NewPassword::MIN_LENGTH, example: 'plum-anchor-violet-74', description: 'Rejected if it appears in a known data breach. Only the first 5 characters of its SHA-1 hash leave the server (Have I Been Pwned, k-anonymity).'),
    ]
)]
readonly class RegisterDTO
{
    public function __construct(
        #[ValidUserName]
        public string $name,

        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: Email::MAX_LENGTH)]
        public string $email,

        #[NewPassword]
        public string $password,
    ) {
    }
}
