<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Api\Description\Endpoints;
use Inferno\Api\Description\OpenApi;
use Inferno\Api\Description\Operation;
use Inferno\Api\Description\Schemas;

/**
 * Holds every answer of the REST API that a test gets against the OpenAPI
 * description: the call is described, it may answer with this status, and
 * the body has exactly the properties and types the description names. What
 * a successful request sent has to be described as well.
 */
final class ApiContract
{
    /**
     * @param array<array-key, mixed> $sent the body of the request
     * @return list<string>
     */
    public static function problems(string $method, string $path, array $sent, int $status, string $body): array
    {
        $path = (string) preg_replace('~^/api/v1~', '', $path);
        $operation = self::find($method, $path);
        if ($operation === null) {
            // Unknown addresses and methods are refused, which some tests check.
            return in_array($status, [401, 403, 404, 405], true) ? [] : ["{$method} {$path} is not described."];
        }
        // The board may break anywhere; that is for the test to notice.
        if ($status >= 500 && $status !== 503) {
            return [];
        }
        if (!in_array($status, OpenApi::statuses($operation), true)) {
            return ["{$operation->id} is not described to answer {$status}."];
        }
        $problems = [];
        if ($status < 400) {
            $names = array_map(static fn (string $name): string => rtrim($name, '!'), array_keys($operation->body));
            foreach (array_keys($sent) as $name) {
                if (!in_array($name, $names, true) && !($operation->threadFields && preg_match('/^field_\d+$/', (string) $name) === 1)) {
                    $problems[] = "{$operation->id} is not described to take \"{$name}\".";
                }
            }
        }
        $schema = $status >= 400 ? ['$ref' => '#/components/schemas/Error'] : OpenApi::answer($operation);
        if ($schema === null) {
            return [...$problems, ...($body === '' ? [] : ["{$operation->id} is described to answer without a body."])];
        }
        return [...$problems, ...self::check(json_decode($body, false, 128, JSON_THROW_ON_ERROR), $schema, $operation->id)];
    }

    private static function find(string $method, string $path): ?Operation
    {
        return array_find(Endpoints::all(), static fn (Operation $o): bool => $o->method === $method
            && preg_match('~^' . preg_replace('/\\\\\{\w+\\\\\}/', '\d+', preg_quote($o->path, '~')) . '$~', $path) === 1);
    }

    /**
     * The part of JSON Schema that the description uses.
     *
     * @param array<array-key, mixed> $schema
     * @return list<string>
     */
    public static function check(mixed $value, array $schema, string $at): array
    {
        if (is_string($schema['$ref'] ?? null)) {
            $name = substr($schema['$ref'], strlen('#/components/schemas/'));
            $schema = Schemas::all()[$name] ?? throw new \LogicException("There is no schema {$name}.");
        }
        if (is_array($schema['oneOf'] ?? null)) {
            $results = array_map(static fn (mixed $one): array => is_array($one) ? self::check($value, $one, $at) : ['?'], $schema['oneOf']);
            return in_array([], $results, true) ? [] : (array_values($results)[0] ?? []);
        }
        if (!isset($schema['type'])) {
            return [];
        }
        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
        $types = (array) $schema['type'];
        if (!in_array($type, $types, true) && !($type === 'integer' && in_array('number', $types, true))) {
            return ["{$at} is {$type}, not " . implode(' or ', array_map(strval(...), array_filter($types, is_string(...)))) . '.'];
        }
        if ($value === null) {
            return [];
        }
        $problems = [];
        if (is_array($schema['enum'] ?? null) && !in_array($value, $schema['enum'], true)) {
            $problems[] = "{$at} is " . json_encode($value) . ', which is not described.';
        }
        if (is_string($value) && ($schema['format'] ?? null) === 'date-time' && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $value) !== 1) {
            $problems[] = "{$at} is no time: {$value}";
        }
        if (is_string($value) && ($schema['format'] ?? null) === 'uri' && preg_match('~^https?://~', $value) !== 1) {
            $problems[] = "{$at} is no complete address: {$value}";
        }
        if (is_array($value) && is_array($schema['items'] ?? null)) {
            foreach ($value as $i => $item) {
                array_push($problems, ...self::check($item, $schema['items'], "{$at}[{$i}]"));
            }
        }
        if ($value instanceof \stdClass && is_array($schema['properties'] ?? null)) {
            $has = get_object_vars($value);
            foreach ((array) ($schema['required'] ?? []) as $name) {
                if (is_string($name) && !array_key_exists($name, $has)) {
                    $problems[] = "{$at}.{$name} is missing.";
                }
            }
            foreach ($has as $name => $item) {
                $property = $schema['properties'][$name] ?? null;
                if (is_array($property)) {
                    array_push($problems, ...self::check($item, $property, "{$at}.{$name}"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $problems[] = "{$at}.{$name} is not described.";
                }
            }
        }
        return $problems;
    }
}
