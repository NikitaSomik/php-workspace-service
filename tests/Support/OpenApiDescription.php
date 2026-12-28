<?php

declare(strict_types=1);

namespace App\Tests\Support;

use JsonSchema\Validator;

/** What docs/openapi.json promises about an answer, as a JSON Schema the answer can be checked against. */
final readonly class OpenApiDescription
{
    private const string FILE = __DIR__.'/../../docs/openapi.json';
    private const string MEDIA_TYPE = 'application/vnd.api+json';

    /** @param array<string, mixed> $document */
    private function __construct(
        private array $document,
    ) {
    }

    public static function committed(): self
    {
        return new self(json_decode((string) file_get_contents(self::FILE), true, flags: \JSON_THROW_ON_ERROR));
    }

    /** @return list<string> what in the answer differs from its schema; empty for an answer the description gives no schema */
    public function violationsOf(string $method, string $path, int $status, string $body): array
    {
        $schema = $this->findSchemaOfAnswer($method, $path, $status);

        if (null === $schema) {
            return [];
        }

        $answer = json_decode($body, flags: \JSON_THROW_ON_ERROR);
        $validator = new Validator();
        $validator->validate($answer, json_decode(json_encode($schema, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR));

        return array_map(static fn (array $error): string => sprintf('%s: %s', $error['property'], $error['message']), $validator->getErrors());
    }

    /** @return list<string> the members an answer may come without, each by its schema and its place in it */
    public function membersAnAnswerMayLack(): array
    {
        $members = [];

        foreach ($this->document['components']['schemas'] as $name => $schema) {
            if (!str_ends_with($name, 'DTO')) {
                $members = [...$members, ...self::optionalMembersOf($schema, $name)];
            }
        }

        foreach ($this->document['components']['responses'] as $name => $response) {
            $members = [...$members, ...self::optionalMembersOf($response['content'][self::MEDIA_TYPE]['schema'], $name)];
        }

        foreach ($this->document['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                foreach ($operation['responses'] ?? [] as $status => $response) {
                    $members = [...$members, ...self::optionalMembersOf($response['content'][self::MEDIA_TYPE]['schema'] ?? [], sprintf('%s %s %s', strtoupper($method), $path, $status))];
                }
            }
        }

        return $members;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function optionalMembersOf(array $schema, string $place): array
    {
        $members = [];

        foreach ($schema['properties'] ?? [] as $member => $memberSchema) {
            if (!in_array($member, $schema['required'] ?? [], true)) {
                $members[] = $place.'.'.$member;
            }

            $members = [...$members, ...self::optionalMembersOf($memberSchema, $place.'.'.$member)];
        }

        return isset($schema['items']) ? [...$members, ...self::optionalMembersOf($schema['items'], $place)] : $members;
    }

    /** @return array<string, mixed>|null */
    private function findSchemaOfAnswer(string $method, string $path, int $status): ?array
    {
        foreach ($this->document['paths'] as $template => $operations) {
            $pattern = '#^'.preg_replace('/\{\w+}/', '[^/]+', $template).'$#';

            if (isset($operations[strtolower($method)]) && 1 === preg_match($pattern, $path)) {
                return $this->findSchemaIn($operations[strtolower($method)], $status);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $operation
     *
     * @return array<string, mixed>|null
     */
    private function findSchemaIn(array $operation, int $status): ?array
    {
        if (!isset($operation['responses'][$status])) {
            return null;
        }

        $response = $this->toJsonSchema($operation['responses'][$status]);

        return $response['content'][self::MEDIA_TYPE]['schema'] ?? null;
    }

    /**
     * Puts each $ref's target in its place and says OpenAPI 3.0's "nullable" the way JSON Schema does.
     *
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private function toJsonSchema(array $node): array
    {
        if (isset($node['$ref'])) {
            return $this->toJsonSchema($this->targetOf($node['$ref']));
        }

        if (true === ($node['nullable'] ?? null)) {
            $node['type'] = [$node['type'], 'null'];

            if (isset($node['enum'])) {
                $node['enum'][] = null;
            }
        }

        return array_map(fn (mixed $child): mixed => is_array($child) ? $this->toJsonSchema($child) : $child, $node);
    }

    /** @return array<array-key, mixed> */
    private function targetOf(string $ref): array
    {
        return array_reduce(
            explode('/', substr($ref, strlen('#/'))),
            static fn (array $node, string $key): array => $node[$key],
            $this->document,
        );
    }
}
