<?php

declare(strict_types=1);

namespace App\Workspace;

use App\Workspace\Contract\InvitationLinks;
use App\Workspace\Contract\WorkspaceAccess;
use App\Workspace\Repository\WorkspaceRepository;
use App\Workspace\Service\ReplaceInvitationLink;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $di): void {
    $di->services()
        ->defaults()
            ->autowire()
            ->autoconfigure()
        ->load('App\Workspace\\', __DIR__)
            ->exclude([
                __DIR__.'/Contract/',
                __DIR__.'/DTO/',
                __DIR__.'/Entity/',
                __DIR__.'/Enum/',
                __DIR__.'/{di,routing}.php',
            ]);

    // Not services: loading them lets #[AsMessage] map their type names, so that they decode.
    $di->services()
        ->defaults()
            ->autoconfigure()
        ->load('App\Workspace\Contract\Signal\\', __DIR__.'/Contract/Signal/');

    $di->services()->alias(InvitationLinks::class, ReplaceInvitationLink::class);
    $di->services()->alias(WorkspaceAccess::class, WorkspaceRepository::class);
};
