<?php

declare(strict_types=1);

namespace App\Workspace\DTO;

use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\WorkspaceRole;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    required: ['email', 'role'],
    properties: [
        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: Invitation::EMAIL_MAX_LENGTH, example: 'colleague@example.com'),
        new OA\Property(property: 'role', ref: new Model(type: WorkspaceRole::class)),
    ]
)]
readonly class InviteDTO
{
    public function __construct(
        #[Assert\NotBlank]
        // The first is what registration asks; the second refuses what no email can be sent to (`a..b@example.com`).
        #[Assert\Sequentially([new Assert\Email(), new Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT)])]
        #[Assert\Length(max: Invitation::EMAIL_MAX_LENGTH)]
        public string $email,

        #[Assert\Choice(callback: [WorkspaceRole::class, 'values'])]
        public string $role,
    ) {
    }

    public function role(): WorkspaceRole
    {
        return WorkspaceRole::from($this->role);
    }
}
