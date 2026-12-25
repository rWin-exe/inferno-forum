<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Database\Connection;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumMode;
use Inferno\Forum\ThreadType;
use Inferno\Kernel\Clock;
use Inferno\Support\Str;
use Inferno\Warning\WarningService;

/**
 * Writes what threads and posts have beyond their text in forums that offer
 * more: articles, votes for helpful answers, earlier versions of posts,
 * members kept from replying, featured threads and fields of their own.
 *
 * A run that goes on where another stopped writes nothing twice.
 */
final readonly class ThreadDetailsWriter
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ThreadFieldRepository $fields,
        private ThreadFieldValues $values,
    ) {
    }

    /** Makes a thread an article, in a forum of articles (see ImportWriter::forumMode()); elsewhere it stays a discussion. */
    public function article(int $threadId): void
    {
        $this->db->execute('UPDATE threads SET thread_type = ? WHERE id = ? AND node_id IN (SELECT id FROM nodes WHERE forum_mode = ?)', [ThreadType::Article->value, $threadId, ForumMode::Articles->value]);
    }

    /**
     * Members who found an answer helpful, not its author among them.
     *
     * @param array<int, int> $votes member => when
     */
    public function helpful(int $postId, array $votes): int
    {
        unset($votes[0], $votes[(int) $this->db->scalar('SELECT user_id FROM posts WHERE id = ?', [$postId])]);
        $count = 0;
        foreach ($votes as $userId => $at) {
            $count += $this->db->insertIgnore('post_votes', ['post_id' => $postId, 'user_id' => $userId, 'created_at' => $at], ['post_id', 'user_id']) ? 1 : 0;
        }
        $this->db->update('posts', ['vote_count' => (int) $this->db->scalar('SELECT COUNT(*) FROM post_votes WHERE post_id = ?', [$postId])], ['id' => $postId]);
        return $count;
    }

    /** How a post was before an edit: who had written it like that, and from when to when it was so. */
    public function revision(int $postId, string $message, int $userId, string $username, int $createdAt, int $replacedAt): int
    {
        return $this->db->insert('post_revisions', [
            'post_id' => $postId, 'message' => $message, 'user_id' => $userId, 'username' => mb_substr($username, 0, 50), 'created_at' => $createdAt, 'replaced_at' => $replacedAt,
        ]);
    }

    /** What the team said below a post for everyone to see, as with a warning about it. */
    public function publicNote(int $postId, string $note): void
    {
        $this->db->update('posts', ['warning_note' => mb_substr(Str::squish(Str::clean($note)), 0, WarningService::MAX_PUBLIC_NOTE)], ['id' => $postId]);
    }

    /** Keeps a member from replying in one thread, until a time (0: until somebody lifts it). */
    public function replyBan(int $threadId, int $userId, int $byUserId, string $reason, int $createdAt, int $expiresAt): bool
    {
        return ($expiresAt === 0 || $expiresAt > $this->clock->timestamp()) && $this->db->insertIgnore('thread_reply_bans', [
            'thread_id' => $threadId, 'user_id' => $userId, 'banned_by_user_id' => $byUserId, 'reason' => mb_substr(Str::squish($reason), 0, 200), 'expires_at' => $expiresAt, 'created_at' => $createdAt,
        ], ['thread_id', 'user_id']);
    }

    public function feature(int $threadId, int $byUserId, int $at, string $excerpt): bool
    {
        $excerpt = Str::squish(Str::clean($excerpt));
        return $this->db->insertIgnore('featured_threads', [
            'thread_id' => $threadId, 'featured_by_user_id' => $byUserId, 'featured_at' => $at, 'excerpt' => $excerpt !== '' ? Str::limit($excerpt, 300) : null,
        ], ['thread_id']);
    }

    /**
     * A field of threads, and the forums it is asked in.
     *
     * @param array<array-key, string> $choices what can be chosen, by the old forum's keys
     * @param list<int> $nodeIds
     * @return array{int, array<array-key, int>} the field, and its options by the old keys
     */
    public function field(string $title, string $description, FieldType $type, array $choices, int $maxLength, bool $isRequired, int $displayOrder, array $nodeIds): array
    {
        $choices = array_slice(array_map(static fn (string $choice): string => mb_substr(Str::squish(Str::clean($choice, multiline: false)), 0, ThreadFieldRepository::OPTION_LENGTH), $choices), 0, ThreadFieldRepository::MAX_OPTIONS, true);
        $id = $this->fields->save(null, [
            'title' => mb_substr(Str::squish(Str::clean($title, multiline: false)), 0, 60),
            'description' => mb_substr(Str::squish(Str::clean($description, multiline: false)), 0, 255),
            'type' => $type,
            'unit' => '',
            'decimals' => $type === FieldType::Number ? 2 : 0,
            'maxLength' => $maxLength > 0 ? min($maxLength, ThreadFieldRepository::MAX_LENGTH) : ThreadFieldRepository::MAX_LENGTH,
            'isRequired' => $isRequired,
            'showInLists' => false,
            'isFilterable' => $type->canFilter(),
            'displayOrder' => $displayOrder,
        ], array_values(array_map(static fn (string $choice): array => ['id' => 0, 'title' => $choice], $choices)), $nodeIds);
        return [$id, $this->options($id, $choices)];
    }

    /**
     * The options of a field that came along before, by the old forum's keys.
     *
     * @param array<array-key, string> $choices
     * @return array<array-key, int>
     */
    public function options(int $fieldId, array $choices): array
    {
        $ids = $this->db->ints('SELECT id FROM thread_field_options WHERE field_id = ? ORDER BY display_order, id', [$fieldId]);
        $keys = array_slice(array_keys($choices), 0, count($ids));
        return array_combine($keys, array_slice($ids, 0, count($keys)));
    }

    /**
     * What a thread says to its fields, unless it says something already.
     *
     * @param array<int, string|list<int>> $answers field => what was entered, or the options chosen
     */
    public function answers(int $threadId, array $answers): int
    {
        if ($answers === [] || $this->db->scalar('SELECT 1 FROM thread_field_values WHERE thread_id = ?', [$threadId]) !== null) {
            return 0;
        }
        $this->values->add($threadId, $answers);
        return count($answers);
    }
}
