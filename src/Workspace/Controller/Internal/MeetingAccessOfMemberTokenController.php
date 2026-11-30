<?php

declare(strict_types=1);

namespace App\Workspace\Controller\Internal;

use App\Auth\Contract\AccessTokens;
use App\Workspace\Contract\WorkspacePermission;
use App\Workspace\Exception\MemberAccessTokenRefusedException;
use App\Workspace\Service\GetMeetingAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestHeader;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

final readonly class MeetingAccessOfMemberTokenController
{
    public function __construct(
        private AccessTokens $accessTokens,
        private GetMeetingAccess $getMeetingAccess,
    ) {
    }

    #[Route(
        '/internal/v1/workspaces/{id}/meeting-access',
        name: 'internal_workspace_meeting_access_of_member_token',
        requirements: ['id' => Requirement::UUID_V7],
        methods: ['GET'],
        format: 'json',
    )]
    public function __invoke(
        Uuid $id,
        #[MapRequestHeader('Member-Access-Token')]
        #[\SensitiveParameter]
        ?string $memberAccessToken = null,
    ): JsonResponse {
        if (null === $memberAccessToken) {
            throw new MemberAccessTokenRefusedException();
        }

        $userId = $this->accessTokens->findUserIdOfLiveToken($memberAccessToken);
        if (null === $userId) {
            throw new MemberAccessTokenRefusedException();
        }

        $access = $this->getMeetingAccess->handle($id, $userId);

        $limits = null;
        if (null !== $access->limits) {
            $limits = ['participants' => $access->limits->participants, 'minutes' => $access->limits->minutes];
        }

        return new JsonResponse([
            'permissions' => array_map(static fn (WorkspacePermission $permission): string => $permission->value, $access->permissions),
            'limits' => $limits,
        ]);
    }
}
