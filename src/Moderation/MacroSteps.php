<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Forum\SuggestionStatus;
use Inferno\Support\Value;

/**
 * What a moderation macro does to a thread, in this order: move it, give it
 * a prefix, add tags, pin or unpin it, sink or raise it, set a suggestion's
 * status, reply, lock or unlock it. Moving comes first, so the prefix, the
 * tags and the reply belong to the forum it ends up in; sinking comes before
 * the reply, so that does not bring the thread up; locking comes last, so a
 * closing reply goes in before the lock.
 */
final readonly class MacroSteps
{
    /**
     * @param int $moveTo the forum to move the thread to; 0 to leave it where it is
     * @param int|null $prefixId the prefix to give it, 0 to remove its prefix, null to leave it
     * @param list<string> $tags tags to add to those it has
     * @param bool|null $sticky pin (true) or unpin (false) it; null to leave it
     * @param string $reply a reply in the runner's name, with {member}, {thread}, {forum} and {moderator}; '' for none
     * @param bool|null $locked lock (true) or unlock (false) it; null to leave it
     * @param bool|null $sunk sink (true) it or let replies raise it again (false); null to leave it
     * @param SuggestionStatus|null $status the status to give a suggestion; null to leave it
     */
    public function __construct(
        public int $moveTo = 0,
        public ?int $prefixId = null,
        public array $tags = [],
        public ?bool $sticky = null,
        public string $reply = '',
        public ?bool $locked = null,
        public ?bool $sunk = null,
        public ?SuggestionStatus $status = null,
    ) {
    }

    public static function fromJson(string $json): self
    {
        $data = Value::map(json_decode($json, true));
        return new self(
            moveTo: max(0, Value::int($data['move_to'] ?? 0)),
            prefixId: isset($data['prefix_id']) ? max(0, Value::int($data['prefix_id'])) : null,
            tags: Value::strings($data['tags'] ?? []),
            sticky: isset($data['sticky']) ? Value::bool($data['sticky']) : null,
            reply: Value::string($data['reply'] ?? ''),
            locked: isset($data['locked']) ? Value::bool($data['locked']) : null,
            sunk: isset($data['sunk']) ? Value::bool($data['sunk']) : null,
            status: SuggestionStatus::tryFrom(Value::string($data['status'] ?? '')),
        );
    }

    public function toJson(): string
    {
        return json_encode(array_filter([
            'move_to' => $this->moveTo > 0 ? $this->moveTo : null,
            'prefix_id' => $this->prefixId,
            'tags' => $this->tags !== [] ? $this->tags : null,
            'sticky' => $this->sticky,
            'sunk' => $this->sunk,
            'status' => $this->status?->value,
            'reply' => $this->reply !== '' ? $this->reply : null,
            'locked' => $this->locked,
        ], static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function isEmpty(): bool
    {
        return $this->moveTo === 0 && $this->prefixId === null && $this->tags === [] && $this->sticky === null && $this->sunk === null && $this->status === null && $this->reply === '' && $this->locked === null;
    }
}
