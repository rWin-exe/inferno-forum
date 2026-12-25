<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\User\UserSummary;

/** What the card of a link shows, whether the link leads elsewhere or to a place on the board. */
final readonly class LinkCard
{
    public function __construct(
        /** Where the link leads: a host, or a kind of place on the board. */
        public string $place,
        public string $title,
        public string $text = '',
        /** An address on the board, for pages elsewhere through the image proxy. */
        public string $image = '',
        public string $icon = 'external-link',
        /** Who wrote it, when, and what it is worth knowing in numbers ("5 replies"). */
        public string $author = '',
        public string $count = '',
        public int $time = 0,
        public ?UserSummary $member = null,
    ) {
    }
}
