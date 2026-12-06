<?php

declare(strict_types=1);

namespace App\Auth\EventListener;

use App\Auth\Factory\JwtCookieFactory;
use App\Auth\Service\LogOut;
use App\Shared\Api\JsonApiResponse;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Runs before Lexik's listener, which blocks the access token again: after it, LogOut could
 * no longer tell the token from one logged out before.
 */
#[AsEventListener(event: LogoutEvent::class, priority: 1)]
final readonly class LogoutListener
{
    public function __construct(
        private LogOut $logOut,
        private JwtCookieFactory $cookieFactory,
    ) {
    }

    public function __invoke(LogoutEvent $event): void
    {
        $cookies = $event->getRequest()->cookies;

        $this->logOut->handle(
            plainRefreshToken: $cookies->get(JwtCookieFactory::REFRESH_COOKIE),
            accessToken: $cookies->get(JwtCookieFactory::JWT_COOKIE),
        );

        $event->setResponse($this->logoutResponse());
    }

    private function logoutResponse(): JsonApiResponse
    {
        $response = JsonApiResponse::noContent();
        $response->headers->setCookie($this->cookieFactory->clearJwtCookie());
        $response->headers->setCookie($this->cookieFactory->clearRefreshCookie());
        $response->headers->set('Clear-Site-Data', '"cookies"');

        return $response;
    }
}
