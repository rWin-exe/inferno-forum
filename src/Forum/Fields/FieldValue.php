<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\Support\Str;

use function Inferno\View\calendar_date;
use function Inferno\View\measure;

/**
 * What a thread answers to one of its forum's fields. The value is kept as
 * the database has it: option ids for a choice, digits with a point for a
 * number, 2026-12-24 for a date.
 */
final readonly class FieldValue
{
    /**
     * @param string|list<int> $value
     */
    public function __construct(
        public ThreadField $field,
        public string|array $value,
    ) {
    }

    /** The value as the reader's language writes it. */
    public function text(): string
    {
        return is_array($this->value)
            ? implode(', ', $this->options())
            : self::format($this->field->type, $this->value, $this->field->unit, $this->field->decimals);
    }

    /**
     * The chosen options by id, in the order the field lists them.
     *
     * @return array<int, string>
     */
    public function options(): array
    {
        return is_array($this->value) ? array_intersect_key($this->field->options, array_flip($this->value)) : [];
    }

    public static function format(FieldType $type, string $value, string $unit = '', int $decimals = 0): string
    {
        return match ($type) {
            FieldType::Number => measure((float) $value, $decimals, $unit),
            FieldType::Date => calendar_date($value),
            default => $value,
        };
    }

    /** A web address as people read it, without what every address starts with. */
    public function shortAddress(): string
    {
        return Str::limit(rtrim(preg_replace('~^https?://(www\.)?~', '', $this->text()) ?? '', '/'), 60);
    }

    /**
     * The value for programs: a number as one, the ids of options, or text.
     *
     * @return string|int|float|list<int>
     */
    public function plain(): string|int|float|array
    {
        return match (true) {
            is_array($this->value) => $this->field->type === FieldType::Choice ? ($this->value[0] ?? 0) : $this->value,
            $this->field->type === FieldType::Number => str_contains($this->value, '.') ? (float) $this->value : (int) $this->value,
            default => $this->value,
        };
    }
}
