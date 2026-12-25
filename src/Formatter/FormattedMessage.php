<?php

declare(strict_types=1);

namespace Inferno\Formatter;

/**
 * Result of formatting one message.
 */
final readonly class FormattedMessage
{
    /**
     * @param list<int> $mentionedUserIds members mentioned outside of quotes
     * @param list<int> $quotedPostIds posts quoted directly (not quotes inside quotes)
     * @param list<int> $attachmentIds resolved [attach=N] references
     * @param list<int> $mentionedGroupIds groups mentioned outside of quotes, where groups can be mentioned
     */
    public function __construct(
        /** Safe HTML. */
        public string $html,
        /** Plain text (no markup) for search indexing, excerpts and e-mail. */
        public string $text,
        public array $mentionedUserIds,
        public array $quotedPostIds,
        public array $attachmentIds,
        /** External links plus images; used by spam heuristics. */
        public int $linkCount,
        public array $mentionedGroupIds = [],
    ) {
    }
}
