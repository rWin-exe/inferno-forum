<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use Inferno\Kernel\Attribute\FromConfig;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * @internal Cached description of a single injectable parameter.
 */
final readonly class ParameterSpec
{
    public function __construct(
        public string $name,
        public ?string $type,
        public bool $builtin,
        public bool $nullable,
        public bool $hasDefault,
        public mixed $default,
        public ?string $configKey,
    ) {
    }

    public static function fromReflection(ReflectionParameter $parameter): self
    {
        $type = $parameter->getType();
        $named = $type instanceof ReflectionNamedType ? $type : null;
        // The configuration holds values, no services: most parameters need no look at their attributes.
        $configAttribute = $named === null || $named->isBuiltin() ? ($parameter->getAttributes(FromConfig::class)[0] ?? null) : null;
        $hasDefault = $parameter->isDefaultValueAvailable();

        return new self(
            name: $parameter->getName(),
            type: $named?->getName(),
            builtin: $named?->isBuiltin() ?? true,
            nullable: $type === null || $type->allowsNull(),
            hasDefault: $hasDefault,
            default: $hasDefault ? $parameter->getDefaultValue() : null,
            configKey: $configAttribute?->newInstance()->key,
        );
    }
}
