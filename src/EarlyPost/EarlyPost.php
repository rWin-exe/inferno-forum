<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ThreadType;
use Inferno\Support\Value;

/**
 * A reply or a new thread that waits for its author to sign up or in, or
 * for their account to become active.
 */
final readonly class EarlyPost
{
    /** Why the board could not post it (phrase "early.failure_…"). */
    public const array FAILURES = ['author', 'gone', 'closed', 'permission', 'rules', 'invalid', 'reset', 'error'];

    /**
     * @param int $threadId 0 for a new thread
     * @param string $title the new thread's title, or the title of the thread it replies to
     * @param list<string> $tags
     * @param array<int, string|list<int>> $answers what a new thread says to the forum's fields, by field
     */
    public function __construct(
        public int $id,
        public int $userId,
        public int $nodeId,
        public int $threadId,
        public string $title,
        public string $message,
        public int $prefixId,
        public ThreadType $type,
        public array $tags,
        public array $answers,
        /** The version of the forum's rules accepted with it, 0 for none. */
        public int $rulesVersion,
        public string $attachmentKey,
        public string $ip,
        public string $failure,
        public int $failedAt,
        public int $createdAt,
        /** '' when the forum is gone. */
        public string $forumTitle,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row early_posts columns and the forum's title as forum_title
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            nodeId: (int) $row['node_id'],
            threadId: (int) $row['thread_id'],
            title: (string) $row['title'],
            message: (string) $row['message'],
            prefixId: (int) $row['prefix_id'],
            type: ThreadType::tryFrom((string) $row['thread_type']) ?? ThreadType::Discussion,
            tags: Value::strings(json_decode((string) ($row['tags'] ?? ''), true)),
            answers: ThreadFieldValues::fromJson((string) ($row['field_values'] ?? '')),
            rulesVersion: (int) $row['rules_version'],
            attachmentKey: (string) $row['attachment_key'],
            ip: (string) $row['ip'],
            failure: (string) $row['failure'],
            failedAt: (int) $row['failed_at'],
            createdAt: (int) $row['created_at'],
            forumTitle: (string) ($row['forum_title'] ?? ''),
        );
    }

    public function isReply(): bool
    {
        return $this->threadId > 0;
    }

    public function hasFailed(): bool
    {
        return $this->failedAt > 0;
    }

    /** Why it failed, as one of the reasons the board knows. */
    public function reason(): string
    {
        return in_array($this->failure, self::FAILURES, true) ? $this->failure : 'error';
    }

    public function isFor(int $nodeId, int $threadId): bool
    {
        return $this->threadId === $threadId && ($threadId > 0 || $this->nodeId === $nodeId);
    }
}
