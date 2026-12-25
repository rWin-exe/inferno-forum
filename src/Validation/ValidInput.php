<?php

declare(strict_types=1);

namespace Inferno\Validation;

use LogicException;

/**
 * Input that passed the {@see Validator}, read back with the type each rule
 * produces:
 *
 *   text, textarea, email, url, secret, choice → string()
 *   int → int(), or intOrNull() where an empty optional field matters
 *   bool → bool()
 *   intList → ints()
 *
 * Reading a field the rules did not declare, or as another type, is a
 * mistake in the calling code and throws a LogicException.
 */
final readonly class ValidInput
{
    /**
     * @param array<string, string|int|bool|list<int>|null> $values
     */
    public function __construct(private array $values)
    {
    }

    public function string(string $name): string
    {
        $value = $this->value($name);
        return is_string($value) ? $value : throw self::mismatch($name, 'text');
    }

    /** A whole number; an optional field left empty and without a default reads as 0. */
    public function int(string $name): int
    {
        return $this->intOrNull($name) ?? 0;
    }

    /** A whole number, or null for an optional field left empty and without a default. */
    public function intOrNull(string $name): ?int
    {
        $value = $this->value($name);
        return is_int($value) || $value === null ? $value : throw self::mismatch($name, 'a whole number');
    }

    public function bool(string $name): bool
    {
        $value = $this->value($name);
        return is_bool($value) ? $value : throw self::mismatch($name, 'a yes or no');
    }

    /**
     * @return list<int>
     */
    public function ints(string $name): array
    {
        $value = $this->value($name);
        return is_array($value) ? $value : throw self::mismatch($name, 'a list of whole numbers');
    }

    /**
     * Every field, for passing the whole set on (such as back into a form).
     *
     * @return array<string, string|int|bool|list<int>|null>
     */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @return string|int|bool|list<int>|null
     */
    private function value(string $name): string|int|bool|array|null
    {
        if (!array_key_exists($name, $this->values)) {
            throw new LogicException("The field \"{$name}\" was not validated.");
        }
        return $this->values[$name];
    }

    private static function mismatch(string $name, string $expected): LogicException
    {
        return new LogicException("The field \"{$name}\" does not hold {$expected}.");
    }
}
