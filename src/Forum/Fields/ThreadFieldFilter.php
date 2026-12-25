<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\Support\Value;

/**
 * What a list of threads is filtered by, from the address of the page:
 * f3=12 for an option, f4_from=10&f4_to=50 for a range. Anything that is no
 * answer to the forum's fields is ignored.
 */
final readonly class ThreadFieldFilter
{
    /**
     * @param list<ThreadField> $fields those the forum's list can be filtered by
     * @param list<FieldCondition> $conditions
     */
    private function __construct(
        public array $fields,
        public array $conditions,
    ) {
    }

    /**
     * @param list<ThreadField> $fields what the forum asks
     * @param array<array-key, mixed> $query
     */
    public static function from(array $fields, array $query): self
    {
        $fields = array_values(array_filter($fields, static fn (ThreadField $field): bool => $field->isFilterable));
        $conditions = [];
        foreach ($fields as $field) {
            $name = $field->filterName();
            if ($field->type->hasOptions()) {
                $option = Value::int($query[$name] ?? null);
                if (isset($field->options[$option])) {
                    $conditions[] = new FieldCondition($field, $option);
                }
                continue;
            }
            $read = static fn (mixed $value): string => ($field->type === FieldType::Date
                ? FieldInput::date(trim(Value::string($value)))
                : FieldInput::number(trim(Value::string($value)))) ?? '';
            [$from, $to] = [$read($query[$name . '_from'] ?? null), $read($query[$name . '_to'] ?? null)];
            if ($from !== '' && $to !== '' && FieldInput::comparable($field->type, $from) > FieldInput::comparable($field->type, $to)) {
                [$from, $to] = [$to, $from];
            }
            if ($from !== '' || $to !== '') {
                $conditions[] = new FieldCondition($field, from: $from, to: $to);
            }
        }
        return new self($fields, $conditions);
    }

    public function isActive(): bool
    {
        return $this->conditions !== [];
    }

    /**
     * @return array<string, string> the parameters of every condition
     */
    public function query(): array
    {
        return array_merge(...array_map(static fn (FieldCondition $condition): array => $condition->query(), $this->conditions));
    }

    /**
     * Whether an address says more than the filter it leads to: empty or
     * unknown answers, or numbers written another way.
     *
     * @param array<array-key, mixed> $query
     */
    public function isUntidy(array $query): bool
    {
        $names = [];
        foreach ($this->fields as $field) {
            $name = $field->filterName();
            $names = [...$names, ...($field->type->hasOptions() ? [$name] : [$name . '_from', $name . '_to'])];
        }
        return array_intersect_key($query, array_flip($names)) != $this->query();
    }

    /** What the form says for one of its parameters. */
    public function value(string $parameter): string
    {
        return $this->query()[$parameter] ?? '';
    }
}
