<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\User\Identity;
use Inferno\User\TitleLadder;

use function Inferno\View\member_title;

/**
 * Author details shown next to a post ("postbit").
 */
final readonly class PostAuthor implements Identity
{
    /**
     * Author columns for a query that joins `users u` and `user_groups g`
     * (on u.primary_group_id) to a content table carrying user_id/username.
     */
    public const string COLUMNS = 'u.id AS author_id, u.avatar_version AS author_avatar_version, u.custom_title AS author_custom_title,
            u.created_at AS author_joined_at, u.message_count AS author_message_count,
            u.reaction_score AS author_reaction_score, u.signature_html AS author_signature_html,
            u.is_staff AS author_is_staff, u.is_banned AS author_is_banned, u.show_online AS author_show_online,
            u.last_activity_at AS author_last_activity_at, u.solution_count AS author_solution_count, u.trophy_points AS author_trophy_points,
            g.style AS author_style, ' . TitleLadder::SQL . ' AS author_group_title';

    public function __construct(
        public int $id,
        public string $username,
        public int $avatarVersion,
        public string $styleClass,
        public string $title,
        public int $joinedAt,
        public int $messageCount,
        public int $reactionScore,
        public string $signatureHtml,
        public bool $isStaff,
        public bool $isBanned,
        public bool $isOnline,
        public int $solutionCount = 0,
        public int $trophyPoints = 0,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row post row joined with author columns (prefixed "author_")
     */
    public static function fromRow(array $row, int $onlineSince): self
    {
        $exists = $row['author_id'] !== null;
        return new self(
            id: $exists ? (int) $row['author_id'] : 0,
            username: (string) $row['username'],
            avatarVersion: (int) ($row['author_avatar_version'] ?? 0),
            styleClass: (string) ($row['author_style'] ?? ''),
            title: member_title((string) ($row['author_custom_title'] ?? ''), (string) ($row['author_group_title'] ?? '')),
            joinedAt: (int) ($row['author_joined_at'] ?? 0),
            messageCount: (int) ($row['author_message_count'] ?? 0),
            reactionScore: (int) ($row['author_reaction_score'] ?? 0),
            signatureHtml: (string) ($row['author_signature_html'] ?? ''),
            isStaff: (bool) ($row['author_is_staff'] ?? false),
            isBanned: (bool) ($row['author_is_banned'] ?? false),
            isOnline: $exists && (bool) ($row['author_show_online'] ?? false) && (int) ($row['author_last_activity_at'] ?? 0) >= $onlineSince,
            solutionCount: (int) ($row['author_solution_count'] ?? 0),
            trophyPoints: (int) ($row['author_trophy_points'] ?? 0),
        );
    }
}
