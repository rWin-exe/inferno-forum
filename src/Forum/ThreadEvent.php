<?php

declare(strict_types=1);

namespace Inferno\Forum;

/**
 * Something that happened to a thread as a whole, shown where it happened
 * between the posts: locked, pinned, moved, renamed, merged or split.
 */
final readonly class ThreadEvent
{
    /**
     * @param array<string, mixed> $data what the event needs to be told, e.g. the forums of a move
     */
    public function __construct(
        public int $id,
        public int $threadId,
        public string $event,
        /** 0 when the account no longer exists. */
        public int $userId,
        public array $data,
        /** Whether a change planned earlier was carried out. */
        public bool $scheduled,
        /** The newest post on the board when it happened: posts with a higher id came after it. */
        public int $postMark,
        public int $createdAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row a thread_events row
     */
    public static function fromRow(array $row): self
    {
        $data = is_string($row['data'] ?? null) && $row['data'] !== '' ? json_decode($row['data'], true) : null;
        return new self(
            id: (int) $row['id'],
            threadId: (int) $row['thread_id'],
            event: (string) $row['event'],
            userId: (int) $row['user_id'],
            data: is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : [],
            scheduled: (bool) $row['scheduled'],
            postMark: (int) $row['post_mark'],
            createdAt: (int) $row['created_at'],
        );
    }

    public function int(string $key): int
    {
        $value = $this->data[$key] ?? 0;
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    public function string(string $key): string
    {
        $value = $this->data[$key] ?? '';
        return is_string($value) ? $value : '';
    }
}
