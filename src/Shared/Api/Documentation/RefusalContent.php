<?php

declare(strict_types=1);

namespace App\Shared\Api\Documentation;

use App\Shared\Api\JsonApiResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** The body of a refusal a client can act on, by the codes it may carry. */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class RefusalContent extends OA\MediaType
{
    /**
     * @param non-empty-list<string> $codes
     * @param OA\Property|null       $meta  the facts behind the refusal
     */
    public function __construct(CodeOfRefusal $hasCode, array $codes, ?OA\Property $meta = null)
    {
        $properties = [
            new OA\Property(property: 'status', type: 'string'),
            new OA\Property(property: 'detail', type: 'string'),
            new OA\Property(property: 'code', type: 'string', enum: $codes),
            new OA\Property(property: 'title', type: 'string'),
        ];

        if (null !== $meta) {
            $properties[] = $meta;
        }

        parent::__construct(mediaType: JsonApiResponse::MEDIA_TYPE, schema: new OA\Schema(
            required: ['jsonapi', 'errors'],
            properties: [
                new OA\Property(property: 'jsonapi', ref: new Model(type: JsonApiObjectSchema::class)),
                new OA\Property(property: 'errors', type: 'array', items: new OA\Items(
                    required: CodeOfRefusal::ALWAYS === $hasCode ? ['status', 'detail', 'code', 'title'] : ['status', 'detail'],
                    properties: $properties,
                    type: 'object',
                )),
            ],
            type: 'object',
        ));
    }
}
