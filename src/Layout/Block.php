<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** A block as administrators set it up. */
final readonly class Block
{
    /**
     * @param string $title '' for the board's own wording, or for a text without one
     * @param string $body Markdown, for a text
     * @param int $items how many entries a list shows
     */
    public function __construct(
        public int $id,
        public BlockPlace $place,
        public BlockKind $kind,
        public string $title,
        public string $body,
        public string $bodyHtml,
        public int $items,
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
            place: BlockPlace::from($text('place')),
            kind: BlockKind::from($text('kind')),
            title: $text('title'),
            body: $text('body'),
            bodyHtml: $text('body_html'),
            items: (int) $text('items'),
            audience: Audience::tryFrom($text('audience')) ?? Audience::Staff,
            displayOrder: (int) $text('display_order'),
            isActive: (bool) $text('is_active'),
        );
    }
}
