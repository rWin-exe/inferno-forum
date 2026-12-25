<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\User\UserSummary;

final readonly class Node
{
    public function __construct(
        public int $id,
        public int $parentId,
        public NodeType $type,
        public string $title,
        public string $slug,
        public string $description,
        public string $icon,
        public int $displayOrder,
        public string $linkUrl,
        public int $threadCount,
        public int $postCount,
        public int $lastPostId,
        public int $lastPostAt,
        public int $lastPostUserId,
        public string $lastPostUsername,
        public int $lastThreadId,
        public string $lastThreadTitle,
        public bool $allowPosting,
        public bool $moderateThreads,
        public bool $moderateReplies,
        public bool $countMessages,
        public string $defaultSort,
        public bool $requirePrefix = false,
        public ForumMode $mode = ForumMode::Discussions,
        /** The forum's rules in Markdown, and as rendered when saved. */
        public string $rules = '',
        public string $rulesHtml = '',
        /** Raised with each version members must accept again; 0 while there are no rules. */
        public int $rulesVersion = 0,
        /** Whether members accept the rules before their first message here. */
        public bool $rulesAck = false,
        /** What the editor starts with for a new thread here. */
        public string $threadTemplate = '',
        /** How many open suggestions a member may support here at a time; 0 for any number. */
        public int $voteLimit = 0,
        /** The language members write in here and below, '' if it is not set; see LanguageSections. */
        public string $language = '',
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            parentId: (int) $row['parent_id'],
            type: NodeType::tryFrom((string) $row['node_type']) ?? NodeType::Forum,
            title: (string) $row['title'],
            slug: (string) $row['slug'],
            description: (string) ($row['description'] ?? ''),
            icon: (string) $row['icon'],
            displayOrder: (int) $row['display_order'],
            linkUrl: (string) $row['link_url'],
            threadCount: (int) $row['thread_count'],
            postCount: (int) $row['post_count'],
            lastPostId: (int) $row['last_post_id'],
            lastPostAt: (int) $row['last_post_at'],
            lastPostUserId: (int) $row['last_post_user_id'],
            lastPostUsername: (string) $row['last_post_username'],
            lastThreadId: (int) $row['last_thread_id'],
            lastThreadTitle: (string) $row['last_thread_title'],
            allowPosting: (bool) $row['allow_posting'],
            moderateThreads: (bool) $row['moderate_threads'],
            moderateReplies: (bool) $row['moderate_replies'],
            countMessages: (bool) $row['count_messages'],
            defaultSort: (string) $row['default_sort'],
            requirePrefix: (bool) ($row['require_prefix'] ?? false),
            mode: ForumMode::tryFrom((string) ($row['forum_mode'] ?? '')) ?? ForumMode::Discussions,
            rules: (string) ($row['rules'] ?? ''),
            rulesHtml: (string) ($row['rules_html'] ?? ''),
            rulesVersion: (int) ($row['rules_version'] ?? 0),
            rulesAck: (bool) ($row['rules_ack'] ?? false),
            threadTemplate: (string) ($row['thread_template'] ?? ''),
            voteLimit: (int) ($row['vote_limit'] ?? 0),
            language: (string) ($row['language'] ?? ''),
        );
    }

    public function lastPoster(): ?UserSummary
    {
        return $this->lastPostId === 0 ? null : new UserSummary($this->lastPostUserId, $this->lastPostUsername);
    }
}
