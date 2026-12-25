<?php

declare(strict_types=1);

namespace Inferno\Conversation;

/** A folder a member keeps conversations in. Nobody else sees it. */
final readonly class ConversationFolder
{
    public function __construct(
        public int $id,
        public string $title,
        public int $conversations = 0,
        public int $unread = 0,
    ) {
    }
}
