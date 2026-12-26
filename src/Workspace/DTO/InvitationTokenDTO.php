<?php

declare(strict_types=1);

namespace App\Workspace\DTO;

use App\Workspace\ValueObject\InvitationToken;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    required: ['token'],
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'What follows `#` in the link from the email', example: '3f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e8463f1d0c5b7a92e846'),
    ]
)]
readonly class InvitationTokenDTO
{
    public function __construct(
        #[\SensitiveParameter]
        #[Assert\NotBlank]
        public string $token,
    ) {
    }

    public function token(): InvitationToken
    {
        return InvitationToken::fromPlain($this->token);
    }
}
