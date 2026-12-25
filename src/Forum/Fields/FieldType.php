<?php

declare(strict_types=1);

namespace Inferno\Forum\Fields;

/** What a thread field takes. */
enum FieldType: string
{
    case Text = 'text';
    case Number = 'number';
    /** One of the options the field offers. */
    case Choice = 'choice';
    /** Any number of its options. */
    case Choices = 'choices';
    case Date = 'date';
    case Url = 'url';

    public function hasOptions(): bool
    {
        return $this === self::Choice || $this === self::Choices;
    }

    /** Whether a list is filtered from one value to another. */
    public function isRange(): bool
    {
        return $this === self::Number || $this === self::Date;
    }

    /** What members type freely is found by the search instead. */
    public function canFilter(): bool
    {
        return $this->hasOptions() || $this->isRange();
    }

    /** Whether an answer can hold anything its author likes, such as a phone number. */
    public function isFree(): bool
    {
        return $this === self::Text || $this === self::Url;
    }
}
