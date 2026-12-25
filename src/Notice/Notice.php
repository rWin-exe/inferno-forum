<?php

declare(strict_types=1);

namespace Inferno\Notice;

final readonly class Notice
{
    /**
     * @param list<int> $groupIds members of any of these groups (empty: all members)
     * @param int $maxMessages members with fewer messages see it (0: every member)
     * @param int $startsAt shown from this time (0: at once)
     * @param int $endsAt shown until this time (0: until it is turned off)
     * @param bool $startPageOnly shown at the board's main address only, not on every page
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $message,
        public string $messageHtml,
        public NoticeStyle $style,
        public NoticeAudience $audience,
        public array $groupIds,
        public bool $dismissible,
        public bool $active,
        public int $displayOrder,
        public int $maxMessages = 0,
        public int $startsAt = 0,
        public int $endsAt = 0,
        public bool $startPageOnly = false,
    ) {
    }

    /** Whether the notice is shown at this time: active, started and not yet ended. */
    public function showsAt(int $now): bool
    {
        return $this->active && ($this->startsAt === 0 || $this->startsAt <= $now) && ($this->endsAt === 0 || $now < $this->endsAt);
    }

    /** Whether a member with this many messages is among the notice's newcomers (or it has no limit). */
    public function reachesMemberWith(int $messages): bool
    {
        return $this->maxMessages === 0 || !$this->audience->allowsNewcomers() || $messages < $this->maxMessages;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            message: (string) $row['message'],
            messageHtml: (string) $row['message_html'],
            style: NoticeStyle::tryFrom((string) $row['style']) ?? NoticeStyle::Info,
            audience: NoticeAudience::tryFrom((string) $row['audience']) ?? NoticeAudience::All,
            groupIds: array_values(array_filter(array_map(intval(...), explode(',', (string) $row['group_ids'])))),
            dismissible: (bool) $row['dismissible'],
            active: (bool) $row['active'],
            displayOrder: (int) $row['display_order'],
            maxMessages: (int) ($row['max_messages'] ?? 0),
            startsAt: (int) ($row['starts_at'] ?? 0),
            endsAt: (int) ($row['ends_at'] ?? 0),
            startPageOnly: (bool) ($row['start_page_only'] ?? false),
        );
    }
}
