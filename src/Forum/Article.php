<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Attachment\Attachment;

/** What a thread shows as an article, beyond its text. */
final readonly class Article
{
    /** Instead of an attachment's id: the first image attached to the article is its cover, or it has none. */
    public const int FIRST_IMAGE = 0;
    public const int NO_COVER = -1;

    /** A common estimate for reading on a screen. */
    private const int WORDS_PER_MINUTE = 200;

    public function __construct(
        /** Shown on the card and above the text; null without one, or where the reader may not see attachments. */
        public ?Attachment $cover,
        /** Describes the cover for those who cannot see it; may be empty. */
        public string $coverAlt,
        /** FIRST_IMAGE, NO_COVER or the id of the image the author chose. */
        public int $coverChoice,
        /** The author's own words, or empty. */
        public string $teaser,
        /** The text's first sentences, which stand in for a teaser. */
        public string $opening,
        public int $words,
    ) {
    }

    /** What lists and previews say about the article. */
    public function summary(): string
    {
        return $this->teaser !== '' ? $this->teaser : $this->opening;
    }

    /** How long it takes to read, in whole minutes. */
    public function minutes(): int
    {
        return max(1, (int) ceil($this->words / self::WORDS_PER_MINUTE));
    }
}
