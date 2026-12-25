<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Support\Value;
use Inferno\View\SafeHtml;

use function Inferno\View\message_html;

final readonly class Post
{
    /**
     * @param array<int, int> $reactionCounts reaction id => count
     */
    public function __construct(
        public int $id,
        public int $threadId,
        public int $userId,
        public string $username,
        public int $createdAt,
        public int $position,
        public ContentState $state,
        public string $message,
        public string $messageHtml,
        public int $renderVersion,
        public int $editCount,
        public int $lastEditAt,
        public int $lastEditUserId,
        public int $reactionScore,
        public array $reactionCounts,
        public int $attachCount,
        public string $ip,
        public ?PostAuthor $author = null,
        /** Members who found this reply helpful (question threads). */
        public int $voteCount = 0,
        /** What a moderator who warned the author for this post wrote under it. */
        public string $warningNote = '',
        /** Why it waits for approval, or for a first post why its thread does, as HoldReason keeps it. */
        public string $holdReason = '',
        /** The message with cards for its links, for one reader; null when it is shown as it is stored. */
        public ?string $shownHtml = null,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row, ?PostAuthor $author = null): self
    {
        $counts = json_decode((string) ($row['reaction_counts'] ?: '{}'), true);
        return new self(
            id: (int) $row['id'],
            threadId: (int) $row['thread_id'],
            userId: (int) $row['user_id'],
            username: (string) $row['username'],
            createdAt: (int) $row['created_at'],
            position: (int) $row['position'],
            state: ContentState::tryFrom((string) $row['state']) ?? ContentState::Visible,
            message: (string) $row['message'],
            messageHtml: (string) ($row['message_html'] ?? ''),
            renderVersion: (int) $row['render_version'],
            editCount: (int) $row['edit_count'],
            lastEditAt: (int) $row['last_edit_at'],
            lastEditUserId: (int) $row['last_edit_user_id'],
            reactionScore: (int) $row['reaction_score'],
            reactionCounts: Value::intMap($counts),
            attachCount: (int) $row['attach_count'],
            ip: (string) $row['ip'],
            author: $author,
            voteCount: (int) ($row['vote_count'] ?? 0),
            warningNote: (string) ($row['warning_note'] ?? ''),
            holdReason: (string) ($row['hold_reason'] ?? ''),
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

    public function isFirstPost(Thread $thread): bool
    {
        return $this->id === $thread->firstPostId;
    }

    public function totalReactions(): int
    {
        return array_sum($this->reactionCounts);
    }

    /**
     * The reactions given most, most first (in the board's order when
     * given equally often).
     *
     * @return array<int, int> reaction id => count
     */
    public function topReactions(int $limit): array
    {
        $counts = $this->reactionCounts;
        arsort($counts);
        return array_slice($counts, 0, $limit, true);
    }
}
