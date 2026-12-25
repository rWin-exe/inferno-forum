<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A conversation, or private messages that belong together, by the forum's own numbers. */
final readonly class WoltlabConversation
{
    /**
     * @param array<int, array{read: bool, left: bool}> $people member => whether they had read all of it, and had
     *        put it away until somebody writes again
     * @param non-empty-list<WoltlabPost> $messages in the order of time
     * @param array<int, array{int, int}> $aside those who could not read all of it, or of whom the others did not
     *        know => since when, and until when (0 for no end)
     * @param array<int, string> $folders member => the folder, or label, of their own it had
     */
    public function __construct(
        public int $id,
        public string $title,
        public array $people,
        public array $messages,
        public array $aside = [],
        public array $folders = [],
        public bool $isOpen = true,
    ) {
    }
}
