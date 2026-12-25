<?php

declare(strict_types=1);

namespace Inferno\Trophy;

use Inferno\Forum\PrefixStyle;

final readonly class Trophy
{
    /** The icons a trophy can show, from the board's icon set. */
    public const array ICONS = [
        'trophy', 'award', 'star', 'flame', 'heart', 'thumbs-up', 'message', 'messages',
        'check-circle', 'lightbulb', 'sparkles', 'zap', 'badge-check', 'calendar', 'users', 'book',
    ];

    public function __construct(
        public int $id,
        public string $title,
        public string $description,
        public int $points,
        public string $icon,
        /** Colours come from the prefix palette, which stays readable in both themes. */
        public PrefixStyle $style,
        public Criteria $criteria,
        public bool $isActive,
        public int $displayOrder,
        public int $evaluatedAt,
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
            (string) $row['description'],
            (int) $row['points'],
            in_array($row['icon'], self::ICONS, true) ? (string) $row['icon'] : 'trophy',
            PrefixStyle::tryFrom((string) $row['style']) ?? PrefixStyle::Orange,
            Criteria::fromRow($row),
            (bool) $row['is_active'],
            (int) $row['display_order'],
            (int) $row['evaluated_at'],
        );
    }
}
