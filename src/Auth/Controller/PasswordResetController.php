<?php

declare(strict_types=1);

namespace App\Auth\Controller;

use App\Auth\DTO\RequestPasswordResetDTO;
use App\Auth\DTO\SetPasswordDTO;
use App\Auth\Factory\JwtCookieFactory;
use App\Auth\Service\RequestPasswordReset;
use App\Auth\Service\SetPasswordByLink;
use App\Shared\Api\JsonApiResponse;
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
        private readonly SetPasswordByLink $setPasswordByLink,
        private readonly JwtCookieFactory $cookieFactory,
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

    #[Route('/password-resets', name: 'set_password', methods: ['POST'])]
    #[OA\Post(summary: 'Set a new password by the link from the email', description: 'Ends every session of the user and signs nobody in: the user signs in with the new password.', security: [])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SetPasswordDTO::class)))]
    #[OA\Response(response: 204, description: 'Password set — the browser is told to forget its cookies', headers: [new OA\Header(header: 'Set-Cookie', description: 'access_token and refresh_token cookies cleared', schema: new OA\Schema(type: 'string'))])]
    #[OA\Response(response: 404, description: 'The link has expired, was used or was replaced by a newer one')]
    #[OA\Response(response: 415, description: 'Body is not sent as application/json')]
    #[OA\Response(ref: '#/components/responses/ValidationError', response: 422)]
    #[OA\Response(response: 429, description: 'Too many requests from this IP address')]
    #[RateLimit('password_resets')]
    public function setPassword(#[MapRequestPayload(acceptFormat: 'json')] SetPasswordDTO $dto): Response
    {
        $this->setPasswordByLink->handle($dto->token(), $dto->password);

        $response = JsonApiResponse::noContent();
        $this->cookieFactory->clearCookiesOn($response);

        return $response;
    }
}
