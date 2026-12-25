<?php

declare(strict_types=1);

namespace Inferno\Validation;

use Inferno\Support\Str;

/**
 * Declarative field rule set:
 *
 *   'title' => Field::text()->required()->max(150),
 *   'page'  => Field::int()->min(1)->default(1),
 */
final class Field
{
    public private(set) bool $required = false;
    public private(set) ?int $min = null;
    public private(set) ?int $max = null;
    public private(set) string|int|bool|null $default = null;
    public private(set) bool $multiline = false;
    /** @var list<string>|null */
    public private(set) ?array $choices = null;
    public private(set) ?string $pattern = null;
    public private(set) ?string $patternMessage = null;
    public private(set) ?string $confirmedBy = null;

    private function __construct(public readonly FieldType $type)
    {
    }

    public static function text(): self
    {
        return new self(FieldType::Text);
    }

    /** Multi-line text (newlines kept, other control characters stripped). */
    public static function textarea(): self
    {
        $field = new self(FieldType::Text);
        $field->multiline = true;
        return $field;
    }

    public static function email(): self
    {
        return new self(FieldType::Email)->max(254);
    }

    public static function url(): self
    {
        return new self(FieldType::Url)->max(255);
    }

    public static function int(): self
    {
        return new self(FieldType::Integer);
    }

    public static function bool(): self
    {
        $field = new self(FieldType::Boolean);
        $field->default = false;
        return $field;
    }

    /** Raw secret (password); never trimmed or normalised. */
    public static function secret(): self
    {
        return new self(FieldType::Secret);
    }

    /**
     * @param list<string> $choices
     */
    public static function choice(array $choices): self
    {
        $field = new self(FieldType::Choice);
        $field->choices = $choices;
        return $field;
    }

    public static function intList(): self
    {
        return new self(FieldType::IntegerList);
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;
        return $this;
    }

    /** Minimum length (text, in graphemes) or minimum value (int). */
    public function min(int $min): self
    {
        $this->min = $min;
        return $this;
    }

    public function max(int $max): self
    {
        $this->max = $max;
        return $this;
    }

    /** The value of an optional field left empty: text for text fields, a number for int fields. */
    public function default(string|int|bool|null $value): self
    {
        $this->default = $value;
        return $this;
    }

    public function pattern(string $regex, string $messageKey): self
    {
        $this->pattern = $regex;
        $this->patternMessage = $messageKey;
        return $this;
    }

    /** Must equal the value of another field (e.g. password confirmation). */
    public function confirmedBy(string $field): self
    {
        $this->confirmedBy = $field;
        return $this;
    }

    public function length(string $value): int
    {
        return Str::length($value);
    }
}
