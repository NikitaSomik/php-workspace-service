<?php

declare(strict_types=1);

namespace App\Workspace\Controller;

use App\Auth\Contract\AuthenticatedUser;
use App\Shared\Api\Documentation\CodeOfRefusal;
use App\Shared\Api\Documentation\JsonApiContent;
use App\Shared\Api\Documentation\RefusalContent;
use App\Shared\Api\JsonApiResponse;
use App\Shared\Api\PaginatedCollection;
use App\Shared\Api\PaginationLinksBuilder;
use App\Shared\Http\PageQueryDTO;
use App\Workspace\Api\Documentation\InvitationCollectionResponseSchema;
use App\Workspace\Api\Documentation\InvitationResponseSchema;
use App\Workspace\Api\Documentation\PlacesMeta;
use App\Workspace\DTO\InvitationListQueryDTO;
use App\Workspace\DTO\InviteDTO;
use App\Workspace\Entity\Workspace;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\Resource\InvitationResource;
use App\Workspace\Security\MemberWorkspaceValueResolver;
use App\Workspace\Security\WorkspaceVoter;
use App\Workspace\Service\CancelInvitation;
use App\Workspace\Service\InviteToWorkspace;
use App\Workspace\Service\SendInvitationAgain;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1/workspaces/{id}/invitations', name: 'api_workspace_invitation_', requirements: ['id' => Requirement::UUID_V7, 'invitationId' => Requirement::UUID_V7], format: 'json')]
#[OA\Tag(name: 'Workspace invitations')]
#[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
#[OA\Response(ref: '#/components/responses/UnauthorizedError', response: 401)]
final class WorkspaceInvitationController extends AbstractController
{
    public function __construct(
        private readonly InvitationRepository $invitations,
        private readonly InvitationResource $invitationResource,
        private readonly PaginationLinksBuilder $paginationLinksBuilder,
        private readonly InviteToWorkspace $inviteToWorkspace,
        private readonly SendInvitationAgain $sendInvitationAgain,
        private readonly CancelInvitation $cancelInvitation,
    ) {
    }

    #[Route('', name: 'get_all', methods: ['GET'])]
    #[IsGranted(WorkspaceVoter::MANAGE, subject: 'workspace')]
    #[OA\Get(summary: 'Get the invitations to a workspace', description: 'Owners only. Those that wait, that were declined and that expired, newest first.')]
    #[OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(properties: [new OA\Property(property: 'number', type: 'integer', default: 1, maximum: PageQueryDTO::MAX_NUMBER, minimum: 1, example: 1), new OA\Property(property: 'size', type: 'integer', default: 20, maximum: 100, minimum: 1, example: 20)], type: 'object'), style: 'deepObject', explode: true)]
    #[OA\Response(ref: '#/components/responses/ForbiddenError', response: 403)]
    #[OA\Response(response: 200, description: 'Paginated list of invitations', content: new JsonApiContent(ref: new Model(type: InvitationCollectionResponseSchema::class)))]
    #[OA\Response(response: 404, description: 'Workspace not found, or the user is not a member of it')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    public function getAll(
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)]
        InvitationListQueryDTO $query,
        Request $request,
        #[ValueResolver(MemberWorkspaceValueResolver::class)]
        Workspace $workspace,
    ): JsonResponse {
        $total = $this->invitations->countForWorkspaceList($workspace->getId());

        return JsonApiResponse::collection(
            new PaginatedCollection(
                items: $this->invitationResource->toItems($this->invitations->findForWorkspaceList($workspace->getId(), $query->page)),
                pageNumber: $query->page->number,
                pageSize: $query->page->size,
                total: $total,
                links: $this->paginationLinksBuilder->build($request, $query->page->number, $query->page->size, $total),
            ),
        );
    }

    #[Route('', name: 'invite', methods: ['POST'])]
    #[IsGranted(WorkspaceVoter::MANAGE, subject: 'workspace')]
    #[OA\Post(summary: 'Invite an email to a workspace', description: 'Owners only. The answer does not tell whether the email is registered. An invitation holds a place in the plan until it ends, and expires after 7 days.')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: InviteDTO::class)))]
    #[OA\Response(response: 403, description: 'The user is a member but not an owner, or members and waiting invitations take all the places of the plan (`plan_limit_exceeded`)', content: new RefusalContent(CodeOfRefusal::SOMETIMES, ['plan_limit_exceeded'], meta: new PlacesMeta()))]
    #[OA\Response(response: 201, description: 'Invitation created', headers: [new OA\Header(header: 'Location', description: 'URL of the invitations to the workspace', schema: new OA\Schema(type: 'string'))], content: new JsonApiContent(ref: new Model(type: InvitationResponseSchema::class)))]
    #[OA\Response(response: 404, description: 'Workspace not found, or the user is not a member of it')]
    #[OA\Response(response: 409, description: 'The email belongs to a member (`already_member`), or already has an invitation waiting (`already_invited`)', content: new RefusalContent(CodeOfRefusal::ALWAYS, ['already_member', 'already_invited']))]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(response: 429, description: 'The email got 4 messages from this workspace with less than 7 days between any two and did not accept (`invitation_emails_exhausted`), or 100 invitations the user sent in the last 24 hours are not accepted (`unanswered_invitations`)', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before asking again', schema: new OA\Schema(type: 'integer'))], content: new RefusalContent(CodeOfRefusal::ALWAYS, ['invitation_emails_exhausted', 'unanswered_invitations']))]
    public function invite(#[MapRequestPayload(acceptFormat: 'json')] InviteDTO $dto, #[ValueResolver(MemberWorkspaceValueResolver::class)] Workspace $workspace, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        $invitation = $this->inviteToWorkspace->handle($workspace, $dto->email, $dto->role(), inviterId: $user->id());

        return JsonApiResponse::created(
            $this->invitationResource->toItem($invitation),
            $this->generateUrl('api_workspace_invitation_get_all', ['id' => $workspace->getId()->toRfc4122()]),
        );
    }

    #[Route('/{invitationId}/send-again', name: 'send_again', methods: ['POST'])]
    #[IsGranted(WorkspaceVoter::MANAGE, subject: 'workspace')]
    #[OA\Post(summary: 'Send an invitation again', description: 'Owners only. The invitation waits for 7 more days, and one that expired waits again. The link of the last email works until the new one is sent.')]
    #[OA\Parameter(name: 'invitationId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 403, description: 'The user is a member but not an owner, or the invitation has expired and members and waiting invitations take all the places of the plan (`plan_limit_exceeded`)', content: new RefusalContent(CodeOfRefusal::SOMETIMES, ['plan_limit_exceeded'], meta: new PlacesMeta()))]
    #[OA\Response(response: 200, description: 'The invitation, with its new expiry', content: new JsonApiContent(ref: new Model(type: InvitationResponseSchema::class)))]
    #[OA\Response(response: 404, description: 'Workspace not found, or the user is not a member of it; or it has no such invitation, or that one was accepted, declined or cancelled, or expired and its email was invited again since')]
    #[OA\Response(response: 429, description: 'The email got 4 messages from this workspace with less than 7 days between any two and did not accept (`invitation_emails_exhausted`), or 100 invitations the user sent in the last 24 hours are not accepted (`unanswered_invitations`)', headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before asking again', schema: new OA\Schema(type: 'integer'))], content: new RefusalContent(CodeOfRefusal::ALWAYS, ['invitation_emails_exhausted', 'unanswered_invitations']))]
    public function sendAgain(Uuid $invitationId, #[ValueResolver(MemberWorkspaceValueResolver::class)] Workspace $workspace, #[CurrentUser] AuthenticatedUser $user): JsonResponse
    {
        return JsonApiResponse::one($this->invitationResource->toItem($this->sendInvitationAgain->handle($workspace, $invitationId, senderId: $user->id())));
    }

    #[Route('/{invitationId}', name: 'cancel', methods: ['DELETE'])]
    #[IsGranted(WorkspaceVoter::MANAGE, subject: 'workspace')]
    #[OA\Delete(summary: 'Cancel an invitation', description: 'Owners only, and only while it waits.')]
    #[OA\Parameter(name: 'invitationId', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(ref: '#/components/responses/ForbiddenError', response: 403)]
    #[OA\Response(response: 204, description: 'Invitation cancelled')]
    #[OA\Response(response: 404, description: 'Workspace not found, or the user is not a member of it; or it has no such invitation waiting')]
    public function cancel(Uuid $invitationId, #[ValueResolver(MemberWorkspaceValueResolver::class)] Workspace $workspace, #[CurrentUser] AuthenticatedUser $user): Response
    {
        $this->cancelInvitation->handle($workspace, $invitationId, actorId: $user->id());

        return JsonApiResponse::noContent();
    }
}
