<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

use Inferno\View\Runtime;

/** One thing a list of threads is filtered by: an option, or a range of numbers or days. */
final readonly class FieldCondition
{
    public function __construct(
        public ThreadField $field,
        public int $optionId = 0,
        /** The lowest number or first day, '' for any. */
        public string $from = '',
        /** The highest number or last day, '' for any. */
        public string $to = '',
    ) {
    }

    /**
     * @return array<string, string> the parameters that set it
     */
    public function query(): array
    {
        $name = $this->field->filterName();
        return $this->optionId > 0
            ? [$name => (string) $this->optionId]
            : array_filter([$name . '_from' => $this->from, $name . '_to' => $this->to], static fn (string $value): bool => $value !== '');
    }

    /** What it lets through: "Hamburg", "from 10 to 50 €". */
    public function text(): string
    {
        if ($this->optionId > 0) {
            return $this->field->options[$this->optionId] ?? '';
        }
        $show = fn (string $value): string => FieldValue::format($this->field->type, $value, $this->field->unit, $this->field->decimals);
        return match (true) {
            $this->from === '' => Runtime::translator()->get('thread_fields.up_to', ['to' => $show($this->to)]),
            $this->to === '' => Runtime::translator()->get('thread_fields.at_least', ['from' => $show($this->from)]),
            $this->from === $this->to => $show($this->from),
            default => Runtime::translator()->get('thread_fields.between', [
                // What they count is said once: "10 to 50 €".
                'from' => FieldValue::format($this->field->type, $this->from, '', $this->field->decimals),
                'to' => $show($this->to),
            ]),
        };
    }

    /**
     * A query for the ids of the threads it lets through.
     *
     * @return array{string, list<int|float>}
     */
    public function sql(): array
    {
        $sql = 'SELECT thread_id FROM thread_field_values WHERE field_id = ?';
        if ($this->optionId > 0) {
            return [$sql . ' AND option_id = ?', [$this->field->id, $this->optionId]];
        }
        $params = [$this->field->id];
        foreach ([' AND number_value >= ?' => $this->from, ' AND number_value <= ?' => $this->to] as $part => $value) {
            $limit = $value === '' ? null : FieldInput::comparable($this->field->type, $value);
            if ($limit !== null) {
                $sql .= $part;
                $params[] = $limit;
            }
        }
        return [$sql, $params];
    }
}
