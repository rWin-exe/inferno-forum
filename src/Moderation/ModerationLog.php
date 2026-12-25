<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

final readonly class ModerationLog
{
    /** Details shown with an entry; others are ids, kept for the record. */
    private const array SHOWN_DETAILS = ['member', 'days', 'reason', 'old', 'points', 'warning_points', 'tags', 'action', 'run_at', 'forum', 'scheduled', 'assignee', 'profile_post', 'part', 'profile_field', 'reporters', 'macro', 'group', 'suggestion_status', 'files', 'fields'];
    /** More of them for single actions, where there is something to tell: not a 0 or a no. */
    private const array SHOWN_FOR = [
        'thread_merge' => ['from'],
        'post_move' => ['from'],
        'thread_split' => ['from'],
        'member_spam_clean' => ['ban', 'threads', 'posts', 'profile_posts', 'votes', 'conversations', 'addresses', 'domain', 'skipped'],
    ];

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private GuestPageVersion $guestPages,
    ) {
    }

    /**
     * @param array<string, scalar|null> $details
     */
    public function record(Visitor $actor, string $action, string $contentType, int $contentId, string $title = '', int $contentUserId = 0, array $details = []): void
    {
        $this->db->insert('moderation_log', [
            'user_id' => $actor->id,
            'username' => $actor->username,
            'action' => $action,
            'content_type' => $contentType,
            'content_id' => $contentId,
            'content_title' => mb_substr($title, 0, 150),
            'content_user_id' => $contentUserId,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip' => $actor->ip,
            'created_at' => $this->clock->timestamp(),
        ]);
        // Hidden, moved or locked content changes for guests at once.
        $this->guestPages->invalidate();
    }

    /**
     * Something the board did by itself, such as holding a post that enough
     * members reported: no member and no address, shown as the board's doing.
     *
     * @param array<string, scalar|null> $details
     */
    public function recordByBoard(string $action, string $contentType, int $contentId, string $title = '', int $contentUserId = 0, array $details = []): void
    {
        $this->db->insert('moderation_log', [
            'user_id' => 0,
            'username' => '',
            'action' => $action,
            'content_type' => $contentType,
            'content_id' => $contentId,
            'content_title' => mb_substr($title, 0, 150),
            'content_user_id' => $contentUserId,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip' => '',
            'created_at' => $this->clock->timestamp(),
        ]);
        $this->guestPages->invalidate();
    }

    /**
     * Entries, newest first, with the details people can read: who was kept
     * from replying and for how long, a reason, a former title.
     *
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit, int $offset = 0): array
    {
        return array_map(self::present(...), $this->db->select('SELECT * FROM moderation_log ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?', [$limit, $offset]));
    }

    /**
     * An entry with the details people can read in place of the stored ones.
     *
     * @param array<string, scalar|null> $row moderation_log columns
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $details = json_decode((string) ($row['details'] ?? ''), true);
        $details = is_array($details) ? $details : [];
        $more = array_filter(array_intersect_key($details, array_flip(self::SHOWN_FOR[(string) ($row['action'] ?? '')] ?? [])));
        $row['details'] = [...$more, ...array_intersect_key($details, array_flip(self::SHOWN_DETAILS))];
        return $row;
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM moderation_log');
    }
}
