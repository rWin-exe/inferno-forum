<?php

declare(strict_types=1);

namespace Inferno\I18n;

/** A forum, group, notice … with its texts as administrators wrote them. */
final readonly class TranslatableItem
{
    public function __construct(
        public Translatable $type,
        public int $id,
        /** What it is called where it is edited; '' for the settings. */
        public string $name,
        /** What its label is about: the field an option belongs to. */
        public string $context,
        /** @var array<string, string> the originals by field, without empty ones */
        public array $texts,
    ) {
    }

    /** The name of a text's input. */
    public function input(TranslatableField $field): string
    {
        return $this->type->value . '-' . $this->id . '-' . $field->name;
    }

    /**
     * The fields that have a text.
     *
     * @return list<TranslatableField>
     */
    public function fields(): array
    {
        return array_values(array_filter($this->type->fields(), fn (TranslatableField $field): bool => isset($this->texts[$field->name])));
    }
}
