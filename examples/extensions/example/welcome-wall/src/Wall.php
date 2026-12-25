<?php

declare(strict_types=1);

namespace Example\WelcomeWall;

use Inferno\Database\Connection;
use Inferno\Event\MemberJoined;
use Inferno\Kernel\Clock;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;

/**
 * The members on the wall, newest first. Its table is the extension's own
 * (created by its migration, dropped when it is uninstalled); the members
 * themselves come from the board.
 */
final readonly class Wall
{
    /** How long a member counts as new: two weeks. */
    public const int NEW_FOR = 14 * 86400;
    /** How long a member stays on the wall: three months. */
    public const int KEEP_FOR = 90 * 86400;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
    ) {
    }

    /** Listener for MemberJoined. */
    public function welcome(MemberJoined $event): void
    {
        $this->db->insert('example_welcome_wall', [
            'user_id' => $event->member->id,
            'joined_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * @return list<array{member: UserSummary, joined_at: int}>
     */
    public function latest(int $limit): array
    {
        $rows = $this->db->select('SELECT user_id, joined_at FROM example_welcome_wall ORDER BY joined_at DESC, id DESC LIMIT ?', [$limit]);
        $members = $this->users->summaries(array_map(static fn (array $row): int => (int) $row['user_id'], $rows));
        $latest = [];
        foreach ($rows as $row) {
            // Members whose accounts were deleted since are left out.
            if (isset($members[(int) $row['user_id']])) {
                $latest[] = ['member' => $members[(int) $row['user_id']], 'joined_at' => (int) $row['joined_at']];
            }
        }
        return $latest;
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM example_welcome_wall');
    }

    /**
     * Data for the start page's box (the hook "forum.index.sidebar").
     *
     * @param array<string, mixed> $data
     * @return array{members: list<array{member: UserSummary, joined_at: int}>}
     */
    public function sidebar(array $data): array
    {
        return ['members' => $this->latest(5)];
    }

    /** Cron task: forgets members who joined more than three months ago. */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM example_welcome_wall WHERE joined_at < ?', [$this->clock->timestamp() - self::KEEP_FOR]);
    }
}
