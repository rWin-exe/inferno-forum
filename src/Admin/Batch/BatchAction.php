<?php

declare(strict_types=1);

namespace Inferno\Admin\Batch;

use Inferno\Support\Value;

/** What a batch change does to each thread or member it finds. */
final readonly class BatchAction
{
    public const array THREAD_TYPES = ['move', 'lock', 'unlock', 'stick', 'unstick', 'sink', 'unsink', 'prefix', 'tag', 'type', 'status', 'approve', 'restore', 'delete', 'delete_hard'];
    public const array MEMBER_TYPES = ['add_group', 'remove_group', 'primary_group', 'ban', 'delete'];

    /**
     * @param int $targetId the forum to move to, the prefix to give (0 to remove it) or the group
     * @param string $text the tag to add, the kind or the status to give, or the reason for a deletion or a ban
     * @param int $days how long a ban lasts
     * @param bool $removeContent whether deleted members' posts go too
     */
    public function __construct(
        public string $type,
        public int $targetId = 0,
        public string $text = '',
        public int $days = 0,
        public bool $removeContent = false,
    ) {
    }

    /** Deletions that cannot be taken back (threads for good, members' accounts): they ask for an explicit yes. */
    public function isFinal(string $kind): bool
    {
        return $kind === BatchJobs::THREADS ? $this->type === 'delete_hard' : $this->type === 'delete';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'target_id' => $this->targetId, 'text' => $this->text, 'days' => $this->days, 'remove_content' => $this->removeContent];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: Value::string($data['type'] ?? ''),
            targetId: Value::int($data['target_id'] ?? 0),
            text: Value::string($data['text'] ?? ''),
            days: Value::int($data['days'] ?? 0),
            removeContent: Value::bool($data['remove_content'] ?? false),
        );
    }
}
