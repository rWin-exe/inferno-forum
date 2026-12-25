<?php

declare(strict_types=1);

namespace Inferno\Api\Description;

/**
 * Pieces of JSON Schema (as OpenAPI 3.1 uses it) for the description of the
 * REST API, short enough to read a list of properties at a glance.
 *
 * @phpstan-type JsonSchema array<string, mixed>
 */
final class Schema
{
    /** @return JsonSchema */
    public static function int(string $description = '', ?int $min = null, ?int $max = null): array
    {
        return self::with(['type' => 'integer'], $description, ['minimum' => $min, 'maximum' => $max]);
    }

    /** @return JsonSchema */
    public static function number(string $description = ''): array
    {
        return self::with(['type' => 'number'], $description);
    }

    /** @return JsonSchema */
    public static function text(string $description = '', ?int $max = null): array
    {
        return self::with(['type' => 'string'], $description, ['maxLength' => $max]);
    }

    /** @return JsonSchema */
    public static function bool(string $description = ''): array
    {
        return self::with(['type' => 'boolean'], $description);
    }

    /**
     * A time in ISO 8601 and UTC.
     *
     * @return JsonSchema
     */
    public static function time(string $description = ''): array
    {
        return self::with(['type' => 'string', 'format' => 'date-time'], $description);
    }

    /** @return JsonSchema */
    public static function url(string $description = ''): array
    {
        return self::with(['type' => 'string', 'format' => 'uri'], $description);
    }

    /**
     * @param list<string> $values
     * @return JsonSchema
     */
    public static function oneOf(array $values, string $description = ''): array
    {
        return self::with(['type' => 'string', 'enum' => $values], $description);
    }

    /**
     * @param JsonSchema $items
     * @return JsonSchema
     */
    public static function listOf(array $items, string $description = ''): array
    {
        return self::with(['type' => 'array', 'items' => $items], $description);
    }

    /**
     * One of the named schemas.
     *
     * @return JsonSchema
     */
    public static function ref(string $name, string $description = ''): array
    {
        return self::with(['$ref' => '#/components/schemas/' . $name], $description);
    }

    /**
     * An object with exactly these properties; a name ending in "?" can be missing.
     *
     * @param array<string, JsonSchema> $properties
     * @return JsonSchema
     */
    public static function object(array $properties, string $description = ''): array
    {
        $named = [];
        $required = [];
        foreach ($properties as $name => $schema) {
            $named[rtrim($name, '?')] = $schema;
            if (!str_ends_with($name, '?')) {
                $required[] = $name;
            }
        }
        return self::with(['type' => 'object', 'properties' => $named, 'required' => $required, 'additionalProperties' => false], $description);
    }

    /**
     * An object whose names depend on what it is about.
     *
     * @return JsonSchema
     */
    public static function map(string $description = ''): array
    {
        return self::with(['type' => 'object'], $description);
    }

    /**
     * @param JsonSchema $schema
     * @return JsonSchema
     */
    public static function nullable(array $schema): array
    {
        $description = is_string($schema['description'] ?? null) ? $schema['description'] : '';
        if (isset($schema['$ref'])) {
            unset($schema['description']);
            return self::with(['oneOf' => [$schema, ['type' => 'null']]], $description);
        }
        $schema['type'] = [$schema['type'] ?? 'object', 'null'];
        if (is_array($schema['enum'] ?? null)) {
            $schema['enum'][] = null;
        }
        return $schema;
    }

    /**
     * A schema's type in words, for the readable reference.
     *
     * @param JsonSchema $schema
     */
    public static function inWords(array $schema): string
    {
        if (is_string($schema['$ref'] ?? null)) {
            return substr($schema['$ref'], strlen('#/components/schemas/'));
        }
        if (is_array($schema['oneOf'] ?? null)) {
            return implode(' or ', array_map(static fn (mixed $one): string => is_array($one) ? self::inWords(self::known($one)) : '', $schema['oneOf']));
        }
        $types = is_array($schema['type'] ?? null) ? $schema['type'] : [$schema['type'] ?? 'any'];
        return implode(' or ', array_map(static fn (mixed $type): string => match (true) {
            $type === 'array' => 'list of ' . (is_array($schema['items'] ?? null) ? self::inWords(self::known($schema['items'])) : 'values'),
            $type === 'string' && ($schema['format'] ?? null) === 'date-time' => 'time',
            $type === 'string' && ($schema['format'] ?? null) === 'uri' => 'address',
            $type === 'string' => 'text',
            $type === 'boolean' => 'true or false',
            is_string($type) => $type,
            default => 'any',
        }, $types));
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return JsonSchema
     */
    public static function known(array $schema): array
    {
        return array_filter($schema, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param JsonSchema $schema
     * @param array<string, int|null> $limits
     * @return JsonSchema
     */
    private static function with(array $schema, string $description, array $limits = []): array
    {
        $schema += array_filter($limits, static fn (?int $limit): bool => $limit !== null);
        return $description === '' ? $schema : $schema + ['description' => $description];
    }
}
