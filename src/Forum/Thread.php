<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Support\Str;
use Inferno\User\UserSummary;

final readonly class Thread
{
    public function __construct(
        public int $id,
        public int $nodeId,
        public int $userId,
        public string $username,
        public string $title,
        public int $createdAt,
        public int $replyCount,
        public int $viewCount,
        public int $firstPostId,
        public int $lastPostId,
        public int $lastPostAt,
        public int $lastPostUserId,
        public string $lastPostUsername,
        public bool $isSticky,
        public bool $isLocked,
        public ContentState $state,
        public bool $hasPoll = false,
        public int $prefixId = 0,
        public ThreadType $type = ThreadType::Discussion,
        public int $solutionPostId = 0,
        /** The post in another thread that this thread answers, or 0. */
        public int $replyToPostId = 0,
        /** Listed by when it was started: new replies do not bring it back to the top. */
        public bool $isSunk = false,
        /** How many members support it; counted for suggestions only, kept if the thread stops being one. */
        public int $voteCount = 0,
        public SuggestionStatus $suggestionStatus = SuggestionStatus::Open,
        /** The suggestion that this one repeats, or 0. */
        public int $duplicateOf = 0,
        // List context (filled by repositories when relevant)
        public ?UserSummary $starter = null,
        public ?UserSummary $lastPoster = null,
        public bool $isUnread = false,
        public bool $isWatched = false,
        /** Whether the visitor supports this suggestion. */
        public bool $hasVoted = false,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            nodeId: (int) $row['node_id'],
            userId: (int) $row['user_id'],
            username: (string) $row['username'],
            title: (string) $row['title'],
            createdAt: (int) $row['created_at'],
            replyCount: (int) $row['reply_count'],
            viewCount: (int) $row['view_count'],
            firstPostId: (int) $row['first_post_id'],
            lastPostId: (int) $row['last_post_id'],
            lastPostAt: (int) $row['last_post_at'],
            lastPostUserId: (int) $row['last_post_user_id'],
            lastPostUsername: (string) $row['last_post_username'],
            isSticky: (bool) $row['is_sticky'],
            isLocked: (bool) $row['is_locked'],
            state: ContentState::tryFrom((string) $row['state']) ?? ContentState::Visible,
            hasPoll: (bool) ($row['has_poll'] ?? false),
            prefixId: (int) ($row['prefix_id'] ?? 0),
            type: ThreadType::tryFrom((string) ($row['thread_type'] ?? '')) ?? ThreadType::Discussion,
            solutionPostId: (int) ($row['solution_post_id'] ?? 0),
            replyToPostId: (int) ($row['reply_to_post_id'] ?? 0),
            isSunk: (bool) ($row['is_sunk'] ?? false),
            voteCount: (int) ($row['vote_count'] ?? 0),
            suggestionStatus: SuggestionStatus::tryFrom((string) ($row['suggestion_status'] ?? '')) ?? SuggestionStatus::Open,
            duplicateOf: (int) ($row['duplicate_of'] ?? 0),
        );
    }

    public function withContext(?UserSummary $starter, ?UserSummary $lastPoster, bool $isUnread, bool $isWatched = false, bool $hasVoted = false): self
    {
        return clone($this, [
            'starter' => $starter,
            'lastPoster' => $lastPoster,
            'isUnread' => $isUnread,
            'isWatched' => $isWatched,
            'hasVoted' => $hasVoted,
        ]);
    }

    public function slug(): string
    {
        return Str::slug($this->title);
    }

    public function pageCount(int $perPage): int
    {
        return max(1, (int) ceil(($this->replyCount + 1) / max(1, $perPage)));
    }

    public function isQuestion(): bool
    {
        return $this->type === ThreadType::Question;
    }

    public function isSolved(): bool
    {
        return $this->type === ThreadType::Question && $this->solutionPostId !== 0;
    }

    public function isSuggestion(): bool
    {
        return $this->type === ThreadType::Suggestion;
    }

    public function isArticle(): bool
    {
        return $this->type === ThreadType::Article;
    }

    public function isVisible(): bool
    {
        return $this->state === ContentState::Visible;
    }
}
