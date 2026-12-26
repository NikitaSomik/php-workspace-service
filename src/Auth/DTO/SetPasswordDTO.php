<?php

declare(strict_types=1);

namespace App\Auth\DTO;

use App\Auth\ValueObject\PasswordResetToken;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    required: ['token', 'password'],
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'What follows `#` in the link from the email', example: '3f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e846'),
        new OA\Property(property: 'password', type: 'string', maxLength: NewPassword::MAX_LENGTH, minLength: NewPassword::MIN_LENGTH, example: 'plum-anchor-violet-74', description: 'Checked as at registration, also against known data breaches.'),
    ]
)]
final readonly class SetPasswordDTO
{
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\NotBlank]
        public string $token,

        #[\SensitiveParameter]
        #[NewPassword]
        public string $password,
    ) {
    }

    public function token(): PasswordResetToken
    {
        return PasswordResetToken::fromPlain($this->token);
    }
}
