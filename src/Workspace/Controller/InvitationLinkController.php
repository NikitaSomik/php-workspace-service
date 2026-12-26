<?php

declare(strict_types=1);

namespace App\Workspace\Controller;

use App\Shared\Api\Documentation\JsonApiContent;
use App\Shared\Api\JsonApiResponse;
use App\Workspace\Api\Documentation\InvitationByLinkResponseSchema;
use App\Workspace\DTO\InvitationTokenDTO;
use App\Workspace\Resource\InvitationByLinkResource;
use App\Workspace\Service\DeclineInvitation;
use App\Workspace\Service\ViewInvitation;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/** For whoever holds the link from the email, with or without an account; the token travels in the body, out of the access log. */
#[Route('/api/v1/invitations', name: 'api_invitation_', format: 'json')]
#[OA\Tag(name: 'Invitation links')]
final class InvitationLinkController extends AbstractController
{
    public function __construct(
        private readonly ViewInvitation $viewInvitation,
        private readonly DeclineInvitation $declineInvitation,
        private readonly InvitationByLinkResource $invitationResource,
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
