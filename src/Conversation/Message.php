<?php

declare(strict_types=1);

namespace Inferno\Conversation;

use Inferno\Forum\PostAuthor;
use Inferno\View\SafeHtml;

use function Inferno\View\message_html;

/**
 * One message in a private conversation.
 */
final readonly class Message
{
    public function __construct(
        public int $id,
        public int $conversationId,
        public int $userId,
        public string $username,
        public int $createdAt,
        public string $message,
        public string $messageHtml,
        public int $renderVersion,
        public string $ip,
        public int $attachCount = 0,
        public ?PostAuthor $author = null,
        /** The message with cards for its links, for one reader; null when it is shown as it is stored. */
        public ?string $shownHtml = null,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row, ?PostAuthor $author = null): self
    {
        return new self(
            id: (int) $row['id'],
            conversationId: (int) $row['conversation_id'],
            userId: (int) $row['user_id'],
            username: (string) $row['username'],
            createdAt: (int) $row['created_at'],
            message: (string) $row['message'],
            messageHtml: (string) ($row['message_html'] ?? ''),
            renderVersion: (int) $row['render_version'],
            ip: (string) $row['ip'],
            attachCount: (int) $row['attach_count'],
            author: $author,
        );
    }

    /** The message as readers see it. */
    public function html(): SafeHtml
    {
        return $this->shownHtml !== null ? new SafeHtml($this->shownHtml) : message_html($this->messageHtml);
    }

    /** The message with what one reader sees of it, such as cards for its links, which are never stored. */
    public function shownAs(string $html): self
    {
        return clone($this, ['shownHtml' => $html]);
    }

    public function withHtml(string $html, int $version): self
    {
        return clone($this, ['messageHtml' => $html, 'renderVersion' => $version]);
    }
}
