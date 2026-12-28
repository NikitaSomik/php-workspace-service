<?php

declare(strict_types=1);

namespace App\Workspace\Api\Documentation;

use OpenApi\Attributes as OA;

/** Written into the answer it belongs to: a schema of its own would require `next_plan`, which the largest plan lacks. */
final class PlacesMeta extends OA\Property
{
    public function __construct()
    {
        parent::__construct(
            property: 'meta',
            description: 'The places of the full plan, and who takes them; comes with `plan_limit_exceeded`',
            required: ['plan', 'limit', 'used', 'members', 'invitations'],
            properties: [
                new OA\Property(property: 'plan', type: 'string', example: 'free'),
                new OA\Property(property: 'limit', type: 'integer', example: 3),
                new OA\Property(property: 'used', type: 'integer', description: 'Members and waiting invitations together', example: 3),
                new OA\Property(property: 'members', type: 'integer', example: 1),
                new OA\Property(property: 'invitations', type: 'integer', example: 2),
                new OA\Property(property: 'next_plan', type: 'string', description: 'Absent on the largest plan', example: 'team'),
            ],
            type: 'object',
        );
    }
}
