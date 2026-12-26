<?php

declare(strict_types=1);

namespace App\Auth;

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $di): void {
    $services = $di->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    $services->load('App\Auth\\', __DIR__)
        ->exclude([
            __DIR__.'/Contract/',
            __DIR__.'/DTO/',
            __DIR__.'/Entity/',
            __DIR__.'/RefreshToken/',
            __DIR__.'/{di,routing}.php',
        ]);

    // Not services: loading them lets #[AsMessage] map their type names, so that they decode.
    $services->load('App\Auth\Contract\Signal\\', __DIR__.'/Contract/Signal/');

    $services->set(Factory\JwtCookieFactory::class)
        ->arg('$jwtTtl', '%app.jwt_ttl%')
        ->arg('$secure', '%app.cookie_secure%');

    $services->set(Service\IssueRefreshToken::class)
        ->arg('$refreshTokenTtl', '%app.refresh_token_ttl%')
        ->arg('$familyTtl', '%app.refresh_token_family_ttl%');

    $services->set(Service\RefreshAccessToken::class)
        ->arg('$reuseWindowSeconds', '%app.refresh_token_reuse_window%');

    $services->set(RefreshToken\RandomRefreshTokenGenerator::class);
    $services->alias(RefreshToken\RefreshTokenGenerator::class, RefreshToken\RandomRefreshTokenGenerator::class);
    $services->alias(Contract\UserDirectory::class, Repository\UserRepository::class);
    $services->alias(Contract\PasswordResetLinks::class, Service\ReplacePasswordResetLink::class);
    $services->alias(Contract\AccessTokens::class, Security\Token\LexikAccessTokens::class);
};
