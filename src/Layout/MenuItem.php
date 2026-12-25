<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** A link of a menu as administrators set it up. */
final readonly class MenuItem
{
    /**
     * @param string $url an address elsewhere or a path on the board, for links that are no standard ones
     * @param string $title '' for the board's own wording of a standard link
     * @param string $icon '' for the icon that goes with it
     */
    public function __construct(
        public int $id,
        public MenuPlace $place,
        public ?StandardLink $standard,
        public string $url,
        public string $title,
        public string $icon,
        public Audience $audience,
        public int $displayOrder,
        public bool $isActive,
    ) {
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn (string $name): string => is_scalar($row[$name] ?? null) ? (string) $row[$name] : '';
        return new self(
            id: (int) $text('id'),
            place: MenuPlace::from($text('place')),
            standard: StandardLink::tryFrom($text('standard')),
            url: $text('url'),
            title: $text('title'),
            icon: $text('icon'),
            // One that is not known is meant for few rather than for all.
            audience: Audience::tryFrom($text('audience')) ?? Audience::Staff,
            displayOrder: (int) $text('display_order'),
            isActive: (bool) $text('is_active'),
        );
    }
}
