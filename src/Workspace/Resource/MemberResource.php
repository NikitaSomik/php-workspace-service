<?php

declare(strict_types=1);

namespace App\Workspace\Resource;

use App\Auth\Contract\UserDirectory;
use App\Auth\Contract\UserIdentity;
use App\Shared\Api\ResourceItem;
use App\Workspace\Contract\WorkspacePermission;
use App\Workspace\Entity\Membership;
use App\Workspace\Enum\WorkspaceRole;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[OA\Schema(
    required: ['type', 'id', 'attributes', 'relationships', 'links'],
    properties: [
        new OA\Property(property: 'type', type: 'string', example: 'workspace_members'),
        new OA\Property(property: 'id', type: 'string', example: '12'),
        new OA\Property(
            property: 'attributes',
            required: ['role', 'joined_at'],
            properties: [
                new OA\Property(property: 'name', type: 'string', description: 'Absent when the account is gone', example: 'Anna Müller'),
                new OA\Property(property: 'email', type: 'string', description: 'Present for owners, and for everyone in their own row', example: 'user@example.com'),
                new OA\Property(property: 'role', ref: new Model(type: WorkspaceRole::class)),
                new OA\Property(property: 'joined_at', type: 'string', format: 'date-time'),
            ],
            type: 'object',
        ),
        new OA\Property(
            property: 'relationships',
            required: ['user', 'workspace'],
            properties: [
                new OA\Property(
                    property: 'user',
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
        new OA\Property(
            property: 'links',
            required: ['self'],
            properties: [
                new OA\Property(property: 'self', type: 'string', example: '/api/v1/workspaces/0195f2f7-1f0a-7db2-b6f6-5d1d48d6752b/members/7'),
            ],
            type: 'object',
        ),
    ]
)]
final readonly class MemberResource
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private UserDirectory $users,
    ) {
    }

    public function toItem(Membership $membership, int $viewerId): ResourceItem
    {
        return $this->toItems([$membership], $viewerId)[0];
    }

    /**
     * @param list<Membership> $memberships
     *
     * @return list<ResourceItem>
     */
    public function toItems(array $memberships, int $viewerId): array
    {
        $identities = $this->users->findIdentitiesByIds(array_map(static fn (Membership $membership): int => $membership->getUserId(), $memberships));

        return array_map(
            fn (Membership $membership): ResourceItem => $this->toItemWithIdentity($membership, $identities[$membership->getUserId()] ?? null, $viewerId),
            $memberships,
        );
    }

    private function selfUrl(Membership $membership): string
    {
        return $this->urls->generate('api_workspace_member_get', [
            'id' => $membership->getWorkspace()->getId()->toRfc4122(),
            'userId' => $membership->getUserId(),
        ]);
    }

    private function toItemWithIdentity(Membership $membership, ?UserIdentity $identity, int $viewerId): ResourceItem
    {
        $attributes = [
            'role' => $membership->getRole()->value,
            'joined_at' => $membership->getJoinedAt()->format(\DateTimeInterface::ATOM),
        ];

        if (null !== $identity) {
            $attributes['name'] = $identity->name;

            if ($this->mayViewerSeeEmail($membership, $viewerId)) {
                $attributes['email'] = $identity->email;
            }
        }

        return new ResourceItem(
            type: 'workspace_members',
            id: $membership->getId() ?? throw new \LogicException('Member resource cannot be created for a membership without id.'),
            attributes: $attributes,
            relationships: [
                'user' => ['data' => ['type' => 'users', 'id' => (string) $membership->getUserId()]],
                'workspace' => ['data' => ['type' => 'workspaces', 'id' => $membership->getWorkspace()->getId()->toRfc4122()]],
            ],
            links: ['self' => $this->selfUrl($membership)],
        );
    }

    private function mayViewerSeeEmail(Membership $membership, int $viewerId): bool
    {
        return $membership->getUserId() === $viewerId
            || $membership->getWorkspace()->memberCan($viewerId, WorkspacePermission::MANAGE_WORKSPACE);
    }
}
