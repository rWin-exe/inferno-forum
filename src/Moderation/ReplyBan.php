<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\User\UserSummary;

/**
 * One member kept from replying to one thread.
 */
final readonly class ReplyBan
{
    public function __construct(
        public int $threadId,
        public UserSummary $member,
        /** Null when the moderator's account no longer exists. */
        public ?UserSummary $moderator,
        public string $reason,
        /** 0: until a moderator lifts it. */
        public int $expiresAt,
        public int $createdAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row thread_reply_bans columns, the member as member_*, the moderator as moderator_*
     */
    public static function fromRow(array $row): self
    {
        $moderator = UserSummary::fromRow($row, 'moderator_');
        return new self(
            threadId: (int) $row['thread_id'],
            member: UserSummary::fromRow($row, 'member_'),
            moderator: $moderator->id > 0 && $moderator->username !== '' ? $moderator : null,
            reason: (string) $row['reason'],
            expiresAt: (int) $row['expires_at'],
            createdAt: (int) $row['created_at'],
        );
    }
}
