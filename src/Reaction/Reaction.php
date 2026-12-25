<?php

declare(strict_types=1);

namespace Inferno\Reaction;

use Inferno\I18n\Translator;

final readonly class Reaction
{
    /** Weights an administrator can give a reaction, as its score per use. */
    public const array WEIGHTS = ['positive' => 1, 'neutral' => 0, 'negative' => -1];

    public function __construct(
        public int $id,
        public string $title,
        public string $emoji,
        public int $score,
        public int $displayOrder,
        public bool $isActive,
        /** The phrase of a built-in name (reactions.name_<phrase>), or empty for a name an administrator wrote. */
        public string $phrase = '',
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['title'],
            (string) $row['emoji'],
            (int) $row['score'],
            (int) $row['display_order'],
            (bool) $row['is_active'],
            (string) ($row['phrase'] ?? ''),
        );
    }

    /** The name readers see: a built-in one in their language, one an administrator wrote as written. */
    public function name(Translator $translator): string
    {
        if ($this->phrase !== '') {
            $key = 'reactions.name_' . $this->phrase;
            $name = $translator->get($key);
            if ($name !== $key) {
                return $name;
            }
        }
        return $this->title;
    }

    /** positive, neutral or negative. */
    public function weight(): string
    {
        return $this->score > 0 ? 'positive' : ($this->score < 0 ? 'negative' : 'neutral');
    }
}
