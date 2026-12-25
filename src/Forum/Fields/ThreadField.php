<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

/**
 * Something a forum asks about its threads besides their text: the price of
 * what is for sale, the city of a meeting, the state of a project.
 */
final readonly class ThreadField
{
    /**
     * @param array<int, string> $options what a choice offers, by the option's id, in display order
     * @param list<int> $nodeIds the forums that ask it
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $description,
        public FieldType $type,
        /** Of a number: what it counts, such as "€" or "km". */
        public string $unit,
        /** Of a number: how many decimal places it may have. */
        public int $decimals,
        /** Of a text: its longest length. */
        public int $maxLength,
        public bool $isRequired,
        public bool $showInLists,
        public bool $isFilterable,
        public int $displayOrder,
        public array $options,
        public array $nodeIds,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row a row of thread_fields
     * @param array<int, string> $options
     * @param list<int> $nodeIds
     */
    public static function fromRow(array $row, array $options, array $nodeIds): self
    {
        $type = FieldType::tryFrom((string) $row['field_type']) ?? FieldType::Text;
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            type: $type,
            unit: (string) $row['unit'],
            decimals: (int) $row['decimals'],
            maxLength: (int) $row['max_length'],
            isRequired: (bool) $row['is_required'],
            showInLists: (bool) $row['show_in_lists'],
            isFilterable: (bool) $row['is_filterable'] && $type->canFilter(),
            displayOrder: (int) $row['display_order'],
            options: $options,
            nodeIds: $nodeIds,
        );
    }

    /** The name of its field in forms and in the REST API, and the key of its error. */
    public function inputName(): string
    {
        return 'field_' . $this->id;
    }

    /** The parameter a list is filtered by; numbers and dates add "_from" and "_to". */
    public function filterName(): string
    {
        return 'f' . $this->id;
    }

    /** The title with what a number counts: "Price (€)". */
    public function label(): string
    {
        return $this->unit === '' ? $this->title : $this->title . ' (' . $this->unit . ')';
    }

    /** The steps a number field of a form moves in. */
    public function step(): string
    {
        return $this->decimals === 0 ? '1' : '0.' . str_repeat('0', $this->decimals - 1) . '1';
    }

    /** An answer as its input shows it: a number with all decimal places if it has any, "49.90" for 49.9. */
    public function inputText(string $answer): string
    {
        $places = $this->type === FieldType::Number && FieldInput::number($answer) !== null ? FieldInput::decimals($answer) : 0;
        return $places === 0 ? $answer : $answer . str_repeat('0', max(0, $this->decimals - $places));
    }
}
