<?php

declare(strict_types=1);

namespace Inferno\Admin\Batch;

use Inferno\Support\Value;

/**
 * Which threads a batch change is for. Days are whole days in the time
 * zone of whoever started it, kept as timestamps; 0 means "any".
 */
final readonly class ThreadCriteria
{
    public const array STATES = ['visible', 'moderated', 'deleted'];

    /**
     * @param list<int> $nodeIds forums; empty for all of them
     * @param int|null $prefixId null for any, 0 for threads without a prefix
     * @param int $createdFrom started on or after (0: any)
     * @param int $createdBefore started before (0: any)
     * @param int $lastPostBefore last post before (0: any)
     * @param int|null $maxReplies at most this many replies (null: any)
     * @param int $authorId started by this member (0: anyone)
     * @param bool|null $sticky pinned or not (null: either)
     * @param bool|null $locked locked or not (null: either)
     * @param bool $unsolved only questions without a solution
     * @param bool|null $sunk sunk or not (null: either)
     * @param string $type of this kind only, see ThreadType ('': any)
     * @param string $status only suggestions with this status, see SuggestionStatus ('': any)
     */
    public function __construct(
        public array $nodeIds = [],
        public ?int $prefixId = null,
        public int $createdFrom = 0,
        public int $createdBefore = 0,
        public int $lastPostBefore = 0,
        public ?int $maxReplies = null,
        public int $authorId = 0,
        public string $state = 'visible',
        public ?bool $sticky = null,
        public ?bool $locked = null,
        public bool $unsolved = false,
        public ?bool $sunk = null,
        public string $type = '',
        public string $status = '',
    ) {
    }

    /**
     * The SQL condition on threads (alias t) and its parameters.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function where(): array
    {
        $where = ['t.state = ?'];
        $params = [in_array($this->state, self::STATES, true) ? $this->state : 'visible'];
        if ($this->nodeIds !== []) {
            $where[] = 't.node_id IN (?)';
            $params[] = $this->nodeIds;
        }
        if ($this->prefixId !== null) {
            $where[] = 't.prefix_id = ?';
            $params[] = $this->prefixId;
        }
        foreach ([['t.created_at >= ?', $this->createdFrom], ['t.created_at < ?', $this->createdBefore], ['t.last_post_at < ?', $this->lastPostBefore]] as [$sql, $value]) {
            if ($value > 0) {
                $where[] = $sql;
                $params[] = $value;
            }
        }
        if ($this->maxReplies !== null) {
            $where[] = 't.reply_count <= ?';
            $params[] = $this->maxReplies;
        }
        if ($this->authorId > 0) {
            $where[] = 't.user_id = ?';
            $params[] = $this->authorId;
        }
        foreach ([['t.is_sticky = ?', $this->sticky], ['t.is_locked = ?', $this->locked], ['t.is_sunk = ?', $this->sunk]] as [$sql, $value]) {
            if ($value !== null) {
                $where[] = $sql;
                $params[] = $value;
            }
        }
        foreach ([['t.thread_type = ?', $this->type], ['t.suggestion_status = ?', $this->status]] as [$sql, $value]) {
            if ($value !== '') {
                $where[] = $sql;
                $params[] = $value;
            }
        }
        if ($this->unsolved) {
            $where[] = "t.thread_type = 'question' AND t.solution_post_id = 0";
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'node_ids' => $this->nodeIds, 'prefix_id' => $this->prefixId, 'created_from' => $this->createdFrom, 'created_before' => $this->createdBefore,
            'last_post_before' => $this->lastPostBefore, 'max_replies' => $this->maxReplies, 'author_id' => $this->authorId, 'state' => $this->state,
            'sticky' => $this->sticky, 'locked' => $this->locked, 'unsolved' => $this->unsolved, 'sunk' => $this->sunk,
            'type' => $this->type, 'status' => $this->status,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            nodeIds: Value::ints($data['node_ids'] ?? []),
            prefixId: isset($data['prefix_id']) ? Value::int($data['prefix_id']) : null,
            createdFrom: Value::int($data['created_from'] ?? 0),
            createdBefore: Value::int($data['created_before'] ?? 0),
            lastPostBefore: Value::int($data['last_post_before'] ?? 0),
            maxReplies: isset($data['max_replies']) ? max(0, Value::int($data['max_replies'])) : null,
            authorId: Value::int($data['author_id'] ?? 0),
            state: Value::string($data['state'] ?? 'visible'),
            sticky: isset($data['sticky']) ? Value::bool($data['sticky']) : null,
            locked: isset($data['locked']) ? Value::bool($data['locked']) : null,
            unsolved: Value::bool($data['unsolved'] ?? false),
            sunk: isset($data['sunk']) ? Value::bool($data['sunk']) : null,
            type: Value::string($data['type'] ?? ''),
            status: Value::string($data['status'] ?? ''),
        );
    }
}
