<?php

declare(strict_types=1);

namespace Inferno\Api\Description;

use Inferno\Api\ApiScope;
use Inferno\Kernel\Application;

/**
 * The description of the REST API as an OpenAPI 3.1 document, which tools
 * for clients, tests and references read.
 *
 * @phpstan-import-type JsonSchema from Schema
 */
final class OpenApi
{
    private const array SCOPES = [
        'read' => 'Read what the member can see',
        'write' => 'Write as the member, and change what they wrote',
        'moderate' => 'Do what the member may do as a moderator',
        'admin' => 'Do what the member may do as an administrator',
    ];

    /** Answers that say why a call was refused, by status. */
    private const array REFUSALS = [
        401 => 'No key, an unknown key, or a revoked or expired one.',
        403 => 'The key lacks the scope, or the member may not do this.',
        404 => 'Not found, or not visible to the member.',
        409 => 'It is in that state already, or someone else was faster.',
        422 => 'Invalid input; errors names each field.',
        429 => 'Too many requests; Retry-After gives the seconds to wait.',
        503 => 'The board is closed or being updated.',
    ];

    /**
     * @param string $server the address the paths are below, such as https://forum.example.com/api/v1
     * @return array<string, mixed>
     */
    public static function document(string $server, string $board): array
    {
        $paths = [];
        foreach (Endpoints::all() as $operation) {
            $paths[$operation->path][strtolower($operation->method)] = self::operation($operation);
        }
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $board === '' ? 'Inferno Forum REST API' : $board . ': REST API',
                'version' => Application::VERSION,
                'description' => 'Every call acts for the member the key belongs to and goes through the same checks as the website. The guide is docs/API.md in Inferno Forum.',
            ],
            'servers' => [['url' => $server]],
            'security' => [['key' => []]],
            'tags' => array_map(static fn (string $name, string $description): array => ['name' => $name, 'description' => $description], array_keys(Endpoints::TAGS), array_values(Endpoints::TAGS)),
            'paths' => $paths,
            'components' => [
                'schemas' => Schemas::all(),
                'responses' => array_combine(
                    array_map(self::refusal(...), array_keys(self::REFUSALS)),
                    array_map(static fn (string $description): array => ['description' => $description, 'content' => ['application/json' => ['schema' => Schema::ref('Error')]]], array_values(self::REFUSALS)),
                ),
                'securitySchemes' => ['key' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'description' => 'An API key (ifb_…). Its scopes: ' . implode('; ', array_map(static fn (ApiScope $s): string => $s->value . ' – ' . self::SCOPES[$s->value], ApiScope::cases())) . '.',
                ]],
            ],
        ];
    }

    /**
     * @return list<int> the statuses a call answers with
     */
    public static function statuses(Operation $operation): array
    {
        $statuses = [$operation->status];
        foreach ([
            401 => $operation->scopes !== [],
            403 => true,
            404 => $operation->pathParameters() !== [],
            409 => $operation->conflicts,
            422 => $operation->canBeInvalid() || str_contains($operation->path, '/groups/'),
            429 => $operation->scopes !== [],
            503 => true,
        ] as $status => $applies) {
            if ($applies) {
                $statuses[] = $status;
            }
        }
        return $statuses;
    }

    /**
     * What a successful call answers with; null when that has no body.
     *
     * @return JsonSchema|null
     */
    public static function answer(Operation $operation): ?array
    {
        if ($operation->data === null || $operation->scopes === []) {
            return $operation->data;
        }
        return Schema::object(['data' => $operation->data] + ($operation->meta === null ? [] : ['meta' => $operation->meta]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function operation(Operation $operation): array
    {
        $parameters = array_map(static fn (string $name): array => ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => Schema::int()], $operation->pathParameters());
        foreach ($operation->query as $name => $schema) {
            $parameters[] = array_filter([
                'name' => rtrim($name, '!'),
                'in' => 'query',
                'required' => str_ends_with($name, '!'),
                'description' => $schema['description'] ?? null,
                'schema' => array_diff_key($schema, ['description' => true]),
            ], static fn (mixed $value): bool => $value !== null);
        }
        $answer = self::answer($operation);
        $responses = [];
        foreach (self::statuses($operation) as $status) {
            $responses[(string) $status] = match (true) {
                $status !== $operation->status => ['$ref' => '#/components/responses/' . self::refusal($status)],
                $answer === null => ['description' => 'Done; the answer has no body.'],
                default => ['description' => $operation->summary, 'content' => ['application/json' => ['schema' => $answer]]],
            };
        }
        $scopes = array_map(static fn (ApiScope $s): string => $s->value, $operation->scopes);
        return array_filter([
            'operationId' => $operation->id,
            'tags' => [$operation->tag],
            'summary' => $operation->summary,
            'description' => trim($operation->description . ($scopes === [] ? '' : ' Scope: ' . implode(' or ', $scopes) . '.')),
            'parameters' => $parameters === [] ? null : $parameters,
            'requestBody' => $operation->body === [] ? null : self::body($operation),
            'responses' => $responses,
            // For this one, no key is needed.
            'security' => $scopes === [] ? [] : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function body(Operation $operation): array
    {
        $properties = [];
        $required = [];
        foreach ($operation->body as $name => $schema) {
            $properties[rtrim($name, '!')] = $schema;
            if (str_ends_with($name, '!')) {
                $required[] = rtrim($name, '!');
            }
        }
        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        if ($operation->threadFields) {
            $schema['patternProperties'] = ['^field_[0-9]+$' => ['description' => 'The answer to a thread field']];
        }
        return ['required' => $required !== [], 'content' => ['application/json' => ['schema' => $schema], 'application/x-www-form-urlencoded' => ['schema' => $schema]]];
    }

    private static function refusal(int $status): string
    {
        return match ($status) {
            401 => 'Unauthenticated',
            403 => 'Forbidden',
            404 => 'NotFound',
            409 => 'Conflict',
            422 => 'Invalid',
            429 => 'TooMany',
            default => 'Unavailable',
        };
    }
}
