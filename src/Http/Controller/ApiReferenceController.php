<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Api\ApiScope;
use Inferno\Api\Description\Endpoints;
use Inferno\Api\Description\OpenApi;
use Inferno\Api\Description\Operation;
use Inferno\Api\Description\Schema;
use Inferno\Api\Description\Schemas;
use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

/**
 * The calls of the REST API as a page to read, made from the same
 * description that the board serves to tools. What describes a call is in
 * English in every language, as the names of everything it is about are.
 *
 * @phpstan-import-type JsonSchema from Schema
 * @phpstan-type Row array{name: string, type: string, object: string|null, required: bool, description: string, values: list<string>}
 */
final class ApiReferenceController extends Controller
{
    #[Get('/help/api', name: 'help.api')]
    #[CacheForGuests]
    public function reference(): Response
    {
        $calls = [];
        foreach (Endpoints::all() as $operation) {
            $calls[$operation->tag][] = $this->call($operation);
        }
        return $this->render('help/api', [
            'tags' => Endpoints::TAGS,
            'calls' => $calls,
            'objects' => array_map(fn (array $schema): array => [
                'description' => self::description($schema),
                'rows' => $this->rows(Schema::known(is_array($schema['properties'] ?? null) ? $schema['properties'] : []), is_array($schema['required'] ?? null) ? $schema['required'] : []),
            ], Schemas::all()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(Operation $operation): array
    {
        return [
            'id' => $operation->id,
            'method' => $operation->method,
            'path' => $operation->path,
            'summary' => $operation->summary,
            'description' => $operation->description,
            'scopes' => array_map(static fn (ApiScope $s): string => $s->value, $operation->scopes),
            'query' => $this->inputs($operation->query),
            'body' => $this->inputs($operation->body),
            'threadFields' => $operation->threadFields,
            'data' => $operation->data === null ? null : $this->row('data', $operation->data, true),
            'meta' => $operation->meta === null ? [] : $this->rows(['meta' => $operation->meta], ['meta']),
            'statuses' => OpenApi::statuses($operation),
        ];
    }

    /**
     * @param array<string, JsonSchema> $schemas with "!" behind the names of what is required
     * @return list<Row>
     */
    private function inputs(array $schemas): array
    {
        return array_map(fn (string $name, array $schema): array => $this->row(rtrim($name, '!'), $schema, str_ends_with($name, '!')), array_keys($schemas), array_values($schemas));
    }

    /**
     * Properties one below the other, those of an object in an object as "last_post.id".
     *
     * @param array<string, mixed> $properties
     * @param array<array-key, mixed> $required
     * @return list<Row>
     */
    private function rows(array $properties, array $required, string $prefix = ''): array
    {
        $rows = [];
        foreach ($properties as $name => $schema) {
            $schema = Schema::known(is_array($schema) ? $schema : []);
            $rows[] = $this->row($prefix . $name, $schema, in_array($name, $required, true));
            $items = Schema::known(is_array($schema['items'] ?? null) ? $schema['items'] : []);
            [$inner, $path] = isset($schema['properties']) ? [$schema, "{$prefix}{$name}."] : [$items, "{$prefix}{$name}[]."];
            if (is_array($inner['properties'] ?? null)) {
                array_push($rows, ...$this->rows(Schema::known($inner['properties']), is_array($inner['required'] ?? null) ? $inner['required'] : [], $path));
            }
        }
        return $rows;
    }

    /**
     * @param JsonSchema $schema
     * @return Row
     */
    private function row(string $name, array $schema, bool $required): array
    {
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];
        $first = is_array($schema['oneOf'] ?? null) && is_array($schema['oneOf'][0] ?? null) ? $schema['oneOf'][0] : [];
        $ref = $schema['$ref'] ?? $items['$ref'] ?? $first['$ref'] ?? null;
        $values = $schema['enum'] ?? $items['enum'] ?? [];
        return [
            'name' => $name,
            'type' => Schema::inWords($schema),
            'object' => is_string($ref) ? substr($ref, strlen('#/components/schemas/')) : null,
            'required' => $required,
            'description' => self::description($schema),
            'values' => array_values(array_filter(is_array($values) ? $values : [], is_string(...))),
        ];
    }

    /**
     * @param JsonSchema $schema
     */
    private static function description(array $schema): string
    {
        return is_string($schema['description'] ?? null) ? $schema['description'] : '';
    }
}
