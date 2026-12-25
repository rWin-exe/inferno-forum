<?php

declare(strict_types=1);

namespace Inferno\Invitation;

use SensitiveParameter;

/**
 * A link that brings new members to the board: a personal one that a member
 * gives away, or one of the board, made in the Admin CP.
 */
final readonly class Invitation
{
    public function __construct(
        public int $id,
        #[SensitiveParameter] public string $secret,
        public int $createdBy,
        public bool $forBoard,
        /** What administrators call a link of the board; empty for personal ones. */
        public string $title,
        /** What the invited read when they open the link. */
        public string $note,
        /** The group new members get into, or 0. */
        public int $groupId,
        /** Whether whoever comes this way need not wait for the team's approval. */
        public bool $skipsApproval,
        /** How many people can use it; 0 for any number. */
        public int $maxUses,
        public int $uses,
        public int $createdAt,
        /** 0 for never. */
        public int $expiresAt,
        public int $revokedAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row invitations columns
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            secret: (string) $row['secret'],
            createdBy: (int) $row['created_by_user_id'],
            forBoard: (bool) $row['for_board'],
            title: (string) $row['title'],
            note: (string) $row['note'],
            groupId: (int) $row['group_id'],
            skipsApproval: (bool) $row['skips_approval'],
            maxUses: (int) $row['max_uses'],
            uses: (int) $row['uses'],
            createdAt: (int) $row['created_at'],
            expiresAt: (int) $row['expires_at'],
            revokedAt: (int) $row['revoked_at'],
        );
    }

    /** By the invitation itself; whether its inviter may still invite is looked up by Invitations::state(). */
    public function state(int $now): InvitationState
    {
        return match (true) {
            $this->revokedAt > 0 => InvitationState::Revoked,
            $this->maxUses > 0 && $this->uses >= $this->maxUses => InvitationState::UsedUp,
            $this->expiresAt > 0 && $this->expiresAt <= $now => InvitationState::Expired,
            default => InvitationState::Open,
        };
    }
}
