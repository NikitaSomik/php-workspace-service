<?php

declare(strict_types=1);

namespace App\Workspace\Resource;

use App\Auth\Contract\UserDirectory;
use App\Shared\Api\ResourceItem;
use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\WorkspaceRole;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** The invitation as whoever holds its link sees it, without an account: no ids of people or of the workspace. */
#[OA\Schema(
    required: ['type', 'id', 'attributes'],
    properties: [
        new OA\Property(property: 'type', type: 'string', example: 'workspace_invitations'),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(
            property: 'attributes',
            required: ['workspace_name', 'role', 'email', 'expires_at'],
            properties: [
                new OA\Property(property: 'workspace_name', type: 'string', example: 'Mobile team'),
                new OA\Property(property: 'inviter_name', type: 'string', description: 'Absent when the account is gone', example: 'Anna Müller'),
                new OA\Property(property: 'role', ref: new Model(type: WorkspaceRole::class)),
                new OA\Property(property: 'email', type: 'string', example: 'colleague@example.com'),
                new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
            ],
            type: 'object',
        ),
    ]
)]
final readonly class InvitationByLinkResource
{
    public function __construct(
        private UserDirectory $users,
    ) {
    }

    public function toItem(Invitation $invitation): ResourceItem
    {
        $attributes = ['workspace_name' => $invitation->getWorkspace()->getName()];
        $inviter = $this->users->findIdentitiesByIds([$invitation->getInviterId()])[$invitation->getInviterId()] ?? null;

        if (null !== $inviter) {
            $attributes['inviter_name'] = $inviter->name;
        }

        $attributes['role'] = $invitation->getRole()->value;
        $attributes['email'] = $invitation->getEmail();
        $attributes['expires_at'] = $invitation->getExpiresAt()->format(\DateTimeInterface::ATOM);

        return new ResourceItem(
            type: 'workspace_invitations',
            id: $invitation->getId()->toRfc4122(),
            attributes: $attributes,
        );
    }
}
