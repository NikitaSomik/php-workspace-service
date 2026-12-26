<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\DTO\RequestPasswordResetDTO;
use App\Auth\Service\RequestPasswordReset;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/auth', name: 'api_auth_password_reset_', format: 'json')]
#[OA\Tag(name: 'Auth')]
final class PasswordResetController extends AbstractController
{
    public function __construct(
        private readonly RequestPasswordReset $requestPasswordReset,
    ) {
    }

    #[Route('/password-reset-links', name: 'request_link', methods: ['POST'])]
    #[OA\Post(summary: 'Ask for a link that sets a new password', description: 'The link is sent to the email if it has an account. The answer is the same when it has none, and when the user was sent too many links within an hour.', security: [])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RequestPasswordResetDTO::class)))]
    #[OA\Response(response: 202, description: 'Request accepted, whether the email has an account or not')]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(response: 429, description: 'Too many requests from this IP address')]
    #[RateLimit('password_reset_links')]
    public function requestLink(#[MapRequestPayload(acceptFormat: 'json')] RequestPasswordResetDTO $dto): Response
    {
        $this->requestPasswordReset->handle($dto->email);

        return new Response(status: Response::HTTP_ACCEPTED);
    }
}
