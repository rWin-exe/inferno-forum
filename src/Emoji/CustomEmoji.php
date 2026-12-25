<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use Inferno\Appearance\LookFiles;
use Inferno\Support\Value;

/** One of the board's own emoji: a small picture members write as ":shortcode:". */
final readonly class CustomEmoji
{
    public function __construct(
        public int $id,
        public string $shortcode,
        /** What the picture shows, for people who cannot see it; '' to say the shortcode. */
        public string $name,
        public string $category,
        /** File in the appearance store. */
        public string $file,
        /** The first picture of an animation, for people who prefer less motion; '' for a still picture. */
        public string $still,
        public int $width,
        public int $height,
        public int $displayOrder,
    ) {
    }

    /** @param array<string, scalar|null> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            shortcode: (string) $row['shortcode'],
            name: (string) $row['name'],
            category: (string) $row['category'],
            file: (string) $row['file'],
            still: (string) $row['still'],
            width: Value::int($row['width'], 1),
            height: Value::int($row['height'], 1),
            displayOrder: (int) $row['display_order'],
        );
    }

    /** What stands in for the picture: its description, or the shortcode as words ("party parrot"). */
    public function label(): string
    {
        return $this->name !== '' ? $this->name : trim(strtr($this->shortcode, '_-', '  '));
    }

    public function url(): string
    {
        return LookFiles::url($this->file);
    }

    public function stillUrl(): ?string
    {
        return $this->still !== '' ? LookFiles::url($this->still) : null;
    }

    public function isAnimated(): bool
    {
        return $this->still !== '';
    }

    /** @return list<string> */
    public function files(): array
    {
        return $this->still !== '' ? [$this->file, $this->still] : [$this->file];
    }
}
