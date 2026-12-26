<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\ValueObject\Email;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    required: ['email'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: Email::MAX_LENGTH, example: 'user@example.com'),
    ]
)]
final readonly class RequestPasswordResetDTO
{
    public function __construct(
        // As registration checks it, not stricter: everyone who has an account may ask.
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: Email::MAX_LENGTH)]
        public string $email,
    ) {
    }
}
