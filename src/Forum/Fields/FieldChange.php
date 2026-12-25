<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\Support\Value;

/** One thing a thread says about itself now and did not say before, or the other way round. */
final readonly class FieldChange
{
    /**
     * @param string|list<int> $from empty for no answer
     * @param string|list<int> $to empty for no answer
     */
    public function __construct(
        public ThreadField $field,
        public string|array $from,
        public string|array $to,
    ) {
    }

    /**
     * As a thread's event keeps it.
     *
     * @return array{field: int, from: string|list<int>, to: string|list<int>}
     */
    public function toArray(): array
    {
        return ['field' => $this->field->id, 'from' => $this->from, 'to' => $this->to];
    }

    /**
     * What an event kept, for the fields the forum still has.
     *
     * @param array<int, ThreadField> $fields by id
     */
    public static function fromArray(mixed $data, array $fields): ?self
    {
        $data = Value::map($data);
        $field = $fields[Value::int($data['field'] ?? 0)] ?? null;
        return $field === null ? null : new self($field, self::answer($data['from'] ?? ''), self::answer($data['to'] ?? ''));
    }

    /** The answer it had, as readers see it; empty when it had none. */
    public function before(): string
    {
        return $this->text($this->from);
    }

    /** The answer it has, as readers see it; empty when it has none. */
    public function after(): string
    {
        return $this->text($this->to);
    }

    /**
     * @param string|list<int> $answer
     */
    private function text(string|array $answer): string
    {
        if ($answer === '' || $answer === [] || is_array($answer) !== $this->field->type->hasOptions()) {
            return '';
        }
        $value = new FieldValue($this->field, $answer);
        return $this->field->type === FieldType::Url ? $value->shortAddress() : $value->text();
    }

    /**
     * @return string|list<int>
     */
    private static function answer(mixed $value): string|array
    {
        return is_array($value) ? Value::ints($value) : Value::string($value);
    }
}
