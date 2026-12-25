<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\Api\Documentation\UserResponseSchema;
use App\Auth\DTO\RenameUserDTO;
use App\Auth\Entity\User;
use App\Auth\Resource\UserResource;
use App\Auth\Service\RenameUser;
use App\Shared\Api\Documentation\JsonApiContent;
use App\Shared\Api\JsonApiResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[OA\Tag(name: 'Profile')]
final class ProfileController extends AbstractController
{
    public function __construct(
        private readonly RenameUser $renameUser,
    ) {
    }

    #[Route('/api/v1/profile', name: 'api_profile_me', methods: ['GET'], format: 'json')]
    #[OA\Get(summary: 'Get current authenticated user')]
    #[OA\Response(response: 200, description: 'Current user', content: new JsonApiContent(ref: new Model(type: UserResponseSchema::class)))]
    #[OA\Response(ref: '#/components/responses/UnauthorizedError', response: 401)]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        return JsonApiResponse::one(UserResource::toItem($user));
    }

    #[Route('/api/v1/profile', name: 'api_profile_rename', methods: ['PUT'], format: 'json')]
    #[OA\Put(summary: 'Change the name of the current user')]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RenameUserDTO::class)))]
    #[OA\Response(response: 200, description: 'User renamed', content: new JsonApiContent(ref: new Model(type: UserResponseSchema::class)))]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(ref: '#/components/responses/UnauthorizedError', response: 401)]
    public function rename(#[MapRequestPayload(acceptFormat: 'json')] RenameUserDTO $dto, #[CurrentUser] User $user): JsonResponse
    {
        return JsonApiResponse::one(UserResource::toItem($this->renameUser->handle($user, $dto->name)));
    }
}
