<?php

declare(strict_types=1);

namespace Inferno\Profile;

/**
 * An extra profile field an administrator defined ("Occupation", "Favourite
 * editor"). The audience decides who reads its values: everyone who may see
 * profiles, signed-in members, or staff; members always see their own.
 */
final readonly class ProfileField
{
    public const array TYPES = ['text', 'textarea', 'url', 'choice'];
    public const array AUDIENCES = ['everyone', 'members', 'staff'];

    /**
     * @param list<string> $choices the options of a choice field, as members' answers are kept
     * @param array<string, string> $labels what readers see of an option, where that is something else
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $description,
        public string $type,
        public array $choices,
        public int $maxLength,
        public bool $isRequired,
        public string $audience,
        public bool $showInPosts,
        public int $displayOrder,
        private array $labels = [],
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, string> $labels
     */
    public static function fromRow(array $row, array $labels = []): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            type: in_array($row['field_type'], self::TYPES, true) ? (string) $row['field_type'] : 'text',
            choices: self::lines((string) ($row['choices'] ?? '')),
            maxLength: (int) $row['max_length'],
            isRequired: (bool) $row['is_required'],
            audience: in_array($row['audience'], self::AUDIENCES, true) ? (string) $row['audience'] : 'staff',
            showInPosts: (bool) $row['show_in_posts'],
            displayOrder: (int) $row['display_order'],
            labels: $labels,
        );
    }

    /** An answer as readers see it: an option in their language, anything else as written. */
    public function shown(string $value): string
    {
        return $this->type === 'choice' ? ($this->labels[$value] ?? $value) : $value;
    }

    /** The form field's name for this field's value, and the key of its error. */
    public function inputName(): string
    {
        return 'field_' . $this->id;
    }

    /**
     * The options of a choice field, one per line, without blanks or repeats.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (string $line): string => mb_trim($line), preg_split('/\R/u', $text) ?: []),
            static fn (string $line): bool => $line !== '',
        )));
    }
}
