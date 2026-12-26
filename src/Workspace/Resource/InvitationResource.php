<?php

declare(strict_types=1);

namespace App\Workspace\Resource;

use App\Auth\Contract\UserDirectory;
use App\Auth\Contract\UserIdentity;
use App\Shared\Api\ResourceItem;
use App\Workspace\Entity\Invitation;
use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\Clock\ClockInterface;

#[OA\Schema(
    required: ['type', 'id', 'attributes', 'relationships'],
    properties: [
        new OA\Property(property: 'type', type: 'string', example: 'workspace_invitations'),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(
            property: 'attributes',
            required: ['email', 'role', 'status', 'created_at', 'expires_at'],
            properties: [
                new OA\Property(property: 'email', type: 'string', example: 'colleague@example.com'),
                new OA\Property(property: 'role', ref: new Model(type: WorkspaceRole::class)),
                new OA\Property(property: 'status', ref: new Model(type: InvitationStatus::class)),
                new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
                new OA\Property(property: 'expires_at', type: 'string', format: 'date-time'),
                new OA\Property(property: 'inviter_name', type: 'string', description: 'Absent when the account is gone', example: 'Anna Müller'),
            ],
            type: 'object',
        ),
        new OA\Property(
            property: 'relationships',
            required: ['inviter', 'workspace'],
            properties: [
                new OA\Property(
                    property: 'inviter',
                    required: ['data'],
                    properties: [new OA\Property(property: 'data', required: ['type', 'id'], properties: [new OA\Property(property: 'type', type: 'string', example: 'users'), new OA\Property(property: 'id', type: 'string', example: '7')], type: 'object')],
                    type: 'object',
                ),
                new OA\Property(
                    property: 'workspace',
                    required: ['data'],
                    properties: [new OA\Property(property: 'data', required: ['type', 'id'], properties: [new OA\Property(property: 'type', type: 'string', example: 'workspaces'), new OA\Property(property: 'id', type: 'string', format: 'uuid')], type: 'object')],
                    type: 'object',
                ),
            ],
            type: 'object',
        ),
    ]
)]
final readonly class InvitationResource
{
    public function __construct(
        private UserDirectory $users,
        private ClockInterface $clock,
    ) {
    }

    public function toItem(Invitation $invitation): ResourceItem
    {
        return $this->toItems([$invitation])[0];
    }

    /**
     * @param list<Invitation> $invitations
     *
     * @return list<ResourceItem>
     */
    public function toItems(array $invitations): array
    {
        $inviters = $this->users->findIdentitiesByIds(array_map(static fn (Invitation $invitation): int => $invitation->getInviterId(), $invitations));
        $now = $this->clock->now();

        return array_map(
            fn (Invitation $invitation): ResourceItem => $this->toItemWithInviter($invitation, $inviters[$invitation->getInviterId()] ?? null, $now),
            $invitations,
        );
    }

    private function toItemWithInviter(Invitation $invitation, ?UserIdentity $inviter, \DateTimeImmutable $now): ResourceItem
    {
        $attributes = [
            'email' => $invitation->getEmail(),
            'role' => $invitation->getRole()->value,
            'status' => $invitation->statusAt($now)->value,
            'created_at' => $invitation->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'expires_at' => $invitation->getExpiresAt()->format(\DateTimeInterface::ATOM),
        ];

        if (null !== $inviter) {
            $attributes['inviter_name'] = $inviter->name;
        }

        return new ResourceItem(
            type: 'workspace_invitations',
            id: $invitation->getId()->toRfc4122(),
            attributes: $attributes,
            relationships: [
                'inviter' => ['data' => ['type' => 'users', 'id' => (string) $invitation->getInviterId()]],
                'workspace' => ['data' => ['type' => 'workspaces', 'id' => $invitation->getWorkspace()->getId()->toRfc4122()]],
            ],
        );
    }
}
