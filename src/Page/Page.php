<?php

declare(strict_types=1);

namespace Inferno\Page;

use Inferno\Auth\Visitor;

/**
 * A page of the board's own, such as a legal notice, rules or an FAQ, with
 * its text in each language it was written in.
 */
final readonly class Page
{
    /**
     * @param array<string, PageText> $texts locale => text
     */
    public function __construct(
        public int $id,
        public string $slug,
        public PageAudience $audience,
        public PagePlacement $placement,
        public int $displayOrder,
        public bool $isPublished,
        public int $updatedAt,
        public array $texts,
    ) {
    }

    /**
     * The text to show: in the reader's language, else in the board's, else
     * the first one written.
     */
    public function textFor(string $locale, string $boardLocale): ?PageText
    {
        return $this->texts[$locale] ?? $this->texts[$boardLocale] ?? (array_values($this->texts)[0] ?? null);
    }

    public function isVisibleTo(Visitor $visitor): bool
    {
        return match ($this->audience) {
            PageAudience::Everyone => true,
            PageAudience::Members => !$visitor->isGuest,
            PageAudience::Staff => $visitor->user?->isStaff === true,
        };
    }
}
