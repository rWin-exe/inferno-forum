<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** A post, or a message in a conversation, by the forum's own numbers. */
final readonly class WoltlabPost
{
    /**
     * @param int $thread 0 for a message
     * @param 'visible'|'moderated'|'deleted' $state
     * @param array{int, int, string}|null $deletion by whom, when and why
     * @param array{int, int, int}|null $edit how often it was edited, last by whom and when
     */
    public function __construct(
        public int $id,
        public int $thread,
        public int $user,
        public string $username,
        public int $createdAt,
        public WoltlabText $text,
        /** What stood above it, if it was more than the thread's own title. */
        public string $title = '',
        public string $state = 'visible',
        public ?array $deletion = null,
        public ?array $edit = null,
        public string $ip = '',
    ) {
    }
}
