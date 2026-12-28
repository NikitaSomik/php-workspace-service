<?php

declare(strict_types=1);

namespace App\Workspace\Controller;

use App\Auth\Contract\AuthenticatedUser;
use App\Shared\Api\Documentation\CodeOfRefusal;
use App\Shared\Api\Documentation\JsonApiContent;
use App\Shared\Api\Documentation\RefusalContent;
use App\Shared\Api\JsonApiResponse;
use App\Workspace\Api\Documentation\InvitationByLinkResponseSchema;
use App\Workspace\Api\Documentation\WorkspaceResponseSchema;
use App\Workspace\DTO\InvitationTokenDTO;
use App\Workspace\Resource\InvitationByLinkResource;
use App\Workspace\Resource\WorkspaceResource;
use App\Workspace\Service\AcceptInvitation;
use App\Workspace\Service\DeclineInvitation;
use App\Workspace\Service\ViewInvitation;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** For whoever holds the link from the email; only accepting takes an account. The token travels in the body, out of the access log. */
#[Route('/api/v1/invitations', name: 'api_invitation_', format: 'json')]
#[OA\Tag(name: 'Invitation links')]
final class InvitationLinkController extends AbstractController
{
    public function __construct(
        private readonly ViewInvitation $viewInvitation,
        private readonly AcceptInvitation $acceptInvitation,
        private readonly DeclineInvitation $declineInvitation,
        private readonly InvitationByLinkResource $invitationResource,
        private readonly WorkspaceResource $workspaceResource,
    ) {
    }

    #[Route('/view', name: 'view', methods: ['POST'])]
    #[OA\Post(summary: 'See an invitation by its link', description: 'Needs no account.', security: [])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: InvitationTokenDTO::class)))]
    #[OA\Response(response: 200, description: 'The invitation', content: new JsonApiContent(ref: new Model(type: InvitationByLinkResponseSchema::class)))]
    #[OA\Response(response: 404, description: 'The link leads to no invitation waiting for an answer')]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function view(#[MapRequestPayload(acceptFormat: 'json')] InvitationTokenDTO $dto): JsonResponse
    {
        return JsonApiResponse::one($this->invitationResource->toItem($this->viewInvitation->handle($dto->token())));
    }

    #[Route('/accept', name: 'accept', methods: ['POST'])]
    #[OA\Post(summary: 'Accept an invitation by its link', description: 'Takes the account of the invited email, which becomes a member with the invited role.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: InvitationTokenDTO::class)))]
    #[OA\Response(response: 200, description: 'The workspace the user has joined', content: new JsonApiContent(ref: new Model(type: WorkspaceResponseSchema::class)))]
    #[OA\Response(ref: '#/components/responses/UnauthorizedError', response: 401)]
    #[OA\Response(response: 403, description: 'The account has another email (`invitation_for_another_email`), or members take all the places of the plan (`plan_limit_exceeded`, without `meta`); the invitation goes on waiting', content: new RefusalContent(CodeOfRefusal::ALWAYS, ['invitation_for_another_email', 'plan_limit_exceeded']))]
    #[OA\Response(response: 404, description: 'The link leads to no invitation waiting for an answer')]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function accept(#[MapRequestPayload(acceptFormat: 'json')] InvitationTokenDTO $dto, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        $workspace = $this->acceptInvitation->handle($dto->token(), userId: $user->id(), userEmail: $user->email());

        return JsonApiResponse::one($this->workspaceResource->toItem($workspace, $user->id()));
    }

    #[Route('/decline', name: 'decline', methods: ['POST'])]
    #[OA\Post(summary: 'Decline an invitation by its link', description: 'Needs no account. The place it held in the plan is free again.', security: [])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: InvitationTokenDTO::class)))]
    #[OA\Response(response: 204, description: 'Invitation declined')]
    #[OA\Response(response: 404, description: 'The link leads to no invitation waiting for an answer')]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function decline(#[MapRequestPayload(acceptFormat: 'json')] InvitationTokenDTO $dto): Response
    {
        $this->declineInvitation->handle($dto->token());

        return JsonApiResponse::noContent();
    }
}
