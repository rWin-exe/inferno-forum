<?php

declare(strict_types=1);

namespace Inferno\Conversation;

/**
 * A private conversation as seen by one participant.
 */
final class Conversation
{
    /**
     * @param list<Participant> $participants
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly int $starterUserId,
        public readonly string $starterUsername,
        public readonly int $createdAt,
        public readonly int $replyCount,
        public readonly int $firstMessageId,
        public readonly int $lastMessageId,
        public readonly int $lastMessageAt,
        public readonly int $lastMessageUserId,
        public readonly string $lastMessageUsername,
        public readonly bool $isOpen,
        public readonly ParticipantState $viewerState,
        public readonly bool $isUnread,
        public readonly int $viewerLastReadAt = 0,
        /** Starred by the member looking at it. */
        public readonly bool $isStarred = false,
        /** The folder of that member it stands in (0: none, it is in the inbox). */
        public readonly int $folderId = 0,
        public readonly array $participants = [],
    ) {
    }

    /** Whether the viewing member currently takes part (has not left). */
    public bool $isActiveParticipant {
        get => $this->viewerState === ParticipantState::Active;
    }

    /** @var list<Participant> */
    public array $activeParticipants {
        get => array_values(array_filter($this->participants, static fn (Participant $p): bool => $p->state === ParticipantState::Active));
    }

    /**
     * @param array<string, scalar|null> $row conversation row joined with the viewer's participant columns
     * @param list<Participant> $participants
     */
    public static function fromRow(array $row, array $participants = []): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            starterUserId: (int) $row['starter_user_id'],
            starterUsername: (string) $row['starter_username'],
            createdAt: (int) $row['created_at'],
            replyCount: (int) $row['reply_count'],
            firstMessageId: (int) $row['first_message_id'],
            lastMessageId: (int) $row['last_message_id'],
            lastMessageAt: (int) $row['last_message_at'],
            lastMessageUserId: (int) $row['last_message_user_id'],
            lastMessageUsername: (string) $row['last_message_username'],
            isOpen: (bool) $row['is_open'],
            viewerState: ParticipantState::tryFrom((string) ($row['participant_state'] ?? '')) ?? ParticipantState::Left,
            isUnread: (bool) ($row['participant_unread'] ?? false),
            viewerLastReadAt: (int) ($row['participant_last_read_at'] ?? 0),
            isStarred: (bool) ($row['participant_starred'] ?? false),
            folderId: (int) ($row['participant_folder'] ?? 0),
            participants: $participants,
        );
    }

    public function pageCount(int $perPage): int
    {
        return max(1, (int) ceil(($this->replyCount + 1) / max(1, $perPage)));
    }

    public function isStarter(int $userId): bool
    {
        return $userId > 0 && $userId === $this->starterUserId;
    }
}
