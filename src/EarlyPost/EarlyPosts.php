<?php

declare(strict_types=1);

namespace Inferno\EarlyPost;

use Inferno\Database\Connection;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ThreadType;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;

/**
 * Early posts: replies and threads written before their author had an
 * account, or while they were signed out (EarlyWriting takes them in).
 *
 * A text starts as nobody's; only the session of the guest who wrote it
 * knows its id. Signing up or in makes it the member's (Landing), and the
 * board posts it once the account is active (EarlyPublisher). One that
 * cannot be posted is kept with the reason, for them to change or copy.
 */
final readonly class EarlyPosts
{
    /** Where the session of a guest keeps the ids of what they wrote. */
    public const string SESSION = 'early_posts';

    /** Texts nobody signs up or in for are deleted after this many hours. */
    public const int KEEP_HOURS = 24;
    /** A member's texts are deleted after this many days, whether they still wait or could not be posted. */
    public const int KEEP_DAYS = 30;

    /** What the board keeps for all guests together. */
    private const int MAX_UNCLAIMED = 2000;
    private const int MAX_UNCLAIMED_LENGTH = 20_000_000;

    private const string SELECT = 'SELECT e.*, n.title AS forum_title FROM early_posts e LEFT JOIN nodes n ON n.id = e.node_id';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ContentTranslations $translations,
    ) {
    }

    /** Whether the board can keep another text of a guest. */
    public function hasRoomFor(string $message): bool
    {
        $kept = $this->db->first('SELECT COUNT(*) AS texts, COALESCE(SUM(LENGTH(message)), 0) AS length FROM early_posts WHERE user_id = 0') ?? [];
        return (int) ($kept['texts'] ?? 0) < self::MAX_UNCLAIMED
            && (int) ($kept['length'] ?? 0) + mb_strlen($message) <= self::MAX_UNCLAIMED_LENGTH;
    }

    /**
     * Keeps a text that is nobody's yet.
     *
     * @param list<string> $tags
     * @param array<int, string|list<int>> $answers from ThreadFieldValues::check()
     * @return int its id, for the guest's session
     */
    public function keep(int $nodeId, int $threadId, string $title, string $message, int $prefixId, ThreadType $type, array $tags, array $answers, int $rulesVersion, string $attachmentKey, string $ip): int
    {
        return $this->db->insert('early_posts', [
            'user_id' => 0,
            'node_id' => $nodeId,
            'thread_id' => $threadId,
            'title' => $title,
            'message' => $message,
            'prefix_id' => $prefixId,
            'thread_type' => $type->value,
            'tags' => $tags === [] ? null : json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'field_values' => ThreadFieldValues::toJson($answers),
            'rules_version' => $rulesVersion,
            'attachment_key' => $attachmentKey,
            'ip' => $ip,
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * The texts with these ids that are still nobody's, in the order they
     * were written.
     *
     * @param list<int> $ids
     * @return list<EarlyPost>
     */
    public function unclaimed(array $ids): array
    {
        return $ids === [] ? [] : $this->select('e.user_id = 0 AND e.id IN (?) AND e.created_at > ?', [$ids, $this->unclaimedSince()]);
    }

    /**
     * @param list<int> $ids
     */
    public function discard(array $ids): int
    {
        return $ids === [] ? 0 : $this->db->execute('DELETE FROM early_posts WHERE user_id = 0 AND id IN (?)', [$ids]);
    }

    /**
     * Makes texts that were nobody's a member's.
     *
     * @param list<int> $ids
     */
    public function claim(int $userId, array $ids): void
    {
        if ($ids !== []) {
            $this->db->execute('UPDATE early_posts SET user_id = ? WHERE user_id = 0 AND id IN (?) AND created_at > ?', [$userId, $ids, $this->unclaimedSince()]);
        }
    }

    /**
     * What waits for a member's account to become active, in the order it was
     * written.
     *
     * @return list<EarlyPost>
     */
    public function waitingFor(int $userId): array
    {
        return $this->select('e.user_id = ? AND e.failed_at = 0 AND e.created_at > ?', [$userId, $this->ownedSince()]);
    }

    /**
     * The same for several accounts, by member.
     *
     * @param list<int> $userIds
     * @return array<int, list<EarlyPost>>
     */
    public function waitingForEach(array $userIds): array
    {
        $texts = [];
        if ($userIds !== []) {
            foreach ($this->select('e.user_id IN (?) AND e.failed_at = 0 AND e.created_at > ?', [$userIds, $this->ownedSince()]) as $early) {
                $texts[$early->userId][] = $early;
            }
        }
        return $texts;
    }

    public function countWaitingFor(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM early_posts WHERE user_id = ? AND failed_at = 0 AND created_at > ?', [$userId, $this->ownedSince()]);
    }

    /**
     * All of a member's texts, those that wait and those that could not be
     * posted.
     *
     * @return list<EarlyPost>
     */
    public function of(int $userId): array
    {
        return $userId > 0 ? $this->select('e.user_id = ?', [$userId]) : [];
    }

    public function find(int $userId, int $id): ?EarlyPost
    {
        return $userId > 0 ? ($this->select('e.user_id = ? AND e.id = ?', [$userId, $id])[0] ?? null) : null;
    }

    public function delete(int $userId, int $id): bool
    {
        return $userId > 0 && $this->db->execute('DELETE FROM early_posts WHERE user_id = ? AND id = ?', [$userId, $id]) > 0;
    }

    /** Removes a waiting text to post it: true for the one request that got it. */
    public function take(EarlyPost $early): bool
    {
        return $this->db->execute('DELETE FROM early_posts WHERE id = ? AND failed_at = 0', [$early->id]) === 1;
    }

    /**
     * Keeps a text that could not be posted for its author.
     *
     * @param string $reason one of EarlyPost::FAILURES
     * @return bool false when another request dealt with it first
     */
    public function markFailed(EarlyPost $early, string $reason): bool
    {
        return $this->db->execute(
            'UPDATE early_posts SET failure = ?, failed_at = ? WHERE id = ? AND failed_at = 0',
            [$reason, $this->clock->timestamp(), $early->id],
        ) === 1;
    }

    /** Background task: deletes texts nobody signed in for, and those a member left alone. */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM early_posts WHERE user_id = 0 AND created_at <= ?', [$this->unclaimedSince()])
            + $this->db->execute(
                'DELETE FROM early_posts WHERE user_id > 0 AND ((failed_at = 0 AND created_at <= ?) OR (failed_at > 0 AND failed_at <= ?))',
                [$this->ownedSince(), $this->ownedSince()],
            );
    }

    private function unclaimedSince(): int
    {
        return $this->clock->timestamp() - self::KEEP_HOURS * 3600;
    }

    private function ownedSince(): int
    {
        return $this->clock->timestamp() - self::KEEP_DAYS * 86_400;
    }

    /**
     * @param list<mixed> $bindings
     * @return list<EarlyPost>
     */
    private function select(string $where, array $bindings): array
    {
        return array_map($this->early(...), $this->db->select(self::SELECT . " WHERE {$where} ORDER BY e.id", $bindings));
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function early(array $row): EarlyPost
    {
        return EarlyPost::fromRow($this->translations->joined($row, 'forum_title', Translatable::Forum, 'node_id'));
    }
}
