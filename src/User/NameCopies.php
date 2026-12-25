<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;

/**
 * The copies of members' names kept with what they wrote and did, so that
 * lists and logs show them without a join. After a rename they follow in
 * the background, one table at a time, so that no table is held up for long
 * on a big board.
 */
final readonly class NameCopies
{
    /**
     * Table, name column, the column with the member's id. Every column that
     * keeps a member's name belongs here; a test checks the schema for others.
     *
     * @var list<array{string, string, string}>
     */
    public const array COLUMNS = [
        ['posts', 'username', 'user_id'],
        ['threads', 'username', 'user_id'],
        ['threads', 'last_post_username', 'last_post_user_id'],
        ['nodes', 'last_post_username', 'last_post_user_id'],
        ['conversation_messages', 'username', 'user_id'],
        ['profile_posts', 'username', 'user_id'],
        ['conversations', 'starter_username', 'starter_user_id'],
        ['conversations', 'last_message_username', 'last_message_user_id'],
        ['post_revisions', 'username', 'user_id'],
        ['alerts', 'actor_name', 'actor_id'],
        ['reports', 'content_username', 'content_user_id'],
        ['report_comments', 'username', 'user_id'],
        ['report_comments', 'assigned_username', 'assigned_user_id'],
        ['contact_entries', 'username', 'user_id'],
        ['contact_entries', 'assigned_username', 'assigned_user_id'],
        ['member_notes', 'author_username', 'author_user_id'],
        ['moderation_log', 'username', 'user_id'],
        ['deletion_log', 'username', 'user_id'],
        ['batch_jobs', 'username', 'user_id'],
        ['warnings', 'warned_by_username', 'warned_by_user_id'],
        ['warnings', 'withdrawn_by_username', 'withdrawn_by_user_id'],
    ];

    public function __construct(
        private Connection $db,
        private GuestPageVersion $guestPages,
    ) {
    }

    /** Brings every copy of the member's name up to date (safe to repeat). */
    public function refresh(int $userId): void
    {
        $name = $this->db->scalar('SELECT username FROM users WHERE id = ?', [$userId]);
        if (!is_string($name) || $userId <= 0) {
            return;
        }
        foreach (self::COLUMNS as [$table, $column, $idColumn]) {
            $this->db->execute("UPDATE {$table} SET {$column} = ? WHERE {$idColumn} = ?", [$name, $userId]);
        }
        $this->guestPages->invalidate();
    }
}
