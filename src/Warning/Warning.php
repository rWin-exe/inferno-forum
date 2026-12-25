<?php

declare(strict_types=1);

namespace Inferno\Warning;

final readonly class Warning
{
    public function __construct(
        public int $id,
        public int $userId,
        public int $postId,
        public string $contentTitle,
        public int $warnedByUserId,
        public string $warnedByUsername,
        public int $points,
        public string $reason,
        /** 0 = never expires. */
        public int $expiresAt,
        public bool $expired,
        public int $createdAt,
        /** The prepared reason it was given with; 0 for one of the moderator's own. */
        public int $presetId = 0,
        /** For the member. */
        public string $memberMessage = '',
        /** Only staff see it. */
        public string $staffNote = '',
        /** Shown under the post it is about. */
        public string $publicNote = '',
        /** 0 = not withdrawn. */
        public int $withdrawnAt = 0,
        public string $withdrawnByUsername = '',
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            postId: (int) $row['post_id'],
            contentTitle: (string) $row['content_title'],
            warnedByUserId: (int) $row['warned_by_user_id'],
            warnedByUsername: (string) $row['warned_by_username'],
            points: (int) $row['points'],
            reason: (string) $row['reason'],
            expiresAt: (int) $row['expires_at'],
            expired: (bool) $row['expired'],
            createdAt: (int) $row['created_at'],
            presetId: (int) ($row['preset_id'] ?? 0),
            memberMessage: (string) ($row['member_message'] ?? ''),
            staffNote: (string) ($row['staff_note'] ?? ''),
            publicNote: (string) ($row['public_note'] ?? ''),
            withdrawnAt: (int) ($row['withdrawn_at'] ?? 0),
            withdrawnByUsername: (string) ($row['withdrawn_by_username'] ?? ''),
        );
    }

    public function isWithdrawn(): bool
    {
        return $this->withdrawnAt > 0;
    }

    /** Whether its points count: neither expired nor withdrawn. */
    public function counts(int $now): bool
    {
        return !$this->isWithdrawn() && !$this->expired && ($this->expiresAt === 0 || $this->expiresAt > $now);
    }
}
