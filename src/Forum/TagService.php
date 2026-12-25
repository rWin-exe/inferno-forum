<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\View\Runtime;
use Inferno\Webhook\ContentChanges;
use Time\Duration;

/**
 * Tags on threads: free-form words members add when they start a thread
 * (the author and moderators can change them later), pages listing a tag's
 * threads, and members following tags. "PHP" and "php" are the same tag;
 * the first spelling used is the one shown.
 *
 * What a visitor sees of tags is limited to threads they may read: the tag
 * list counts only visible threads in forums open to them, so tags used
 * only in staff forums or in threads awaiting approval never show up there.
 */
final readonly class TagService
{
    public const int MIN_LENGTH = 2;
    public const int MAX_LENGTH = 30;
    private const string PATTERN = '/^[\p{L}\p{N}][\p{L}\p{N} ._+#-]*$/u';
    private const int CACHE_SECONDS = 300;
    /** Part of every cached list's key: raising it retires them all. */
    private const string VERSION_KEY = 'tags.version';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private ForumPolicy $policy,
        private ModerationLog $log,
        private Cache $cache,
        private ContentChanges $changes,
    ) {
    }

    /**
     * Parses comma-separated input into distinct, valid tag names.
     *
     * @return list<string>
     */
    public function parse(string $input): array
    {
        $names = [];
        foreach (explode(',', $input) as $raw) {
            $name = $this->clean($raw);
            if ($name === '') {
                continue;
            }
            $this->assertValid($name);
            $names[self::key($name)] ??= $name;
        }
        $max = $this->settings->int(Setting::MaxTagsPerThread);
        if (count($names) > $max) {
            throw new ValidationException(['tags' => Runtime::translator()->get('tags.too_many', ['max' => $max])]);
        }
        return array_values($names);
    }

    /**
     * Tags a thread that is being created; the caller has checked that its
     * author may tag threads in the forum.
     *
     * @param list<string> $names from parse()
     */
    public function tagNewThread(int $threadId, int $userId, array $names): void
    {
        if ($names !== []) {
            $this->apply($threadId, $userId, $names);
        }
    }

    /**
     * Replaces an existing thread's tags.
     *
     * @param list<string> $names from parse()
     */
    public function setThreadTags(Visitor $visitor, Thread $thread, array $names): void
    {
        if (!$this->policy->canEditTags($visitor, $thread)) {
            throw new ForbiddenException();
        }
        $this->db->transaction(function () use ($visitor, $thread, $names): void {
            $changed = $this->apply($thread->id, $visitor->id, $names);
            if ($changed) {
                $this->changes->thread($thread, 'tags');
            }
            if ($changed && $visitor->id !== $thread->userId) {
                $this->log->record($visitor, 'thread_tags', 'thread', $thread->id, $thread->title, $thread->userId, ['tags' => implode(', ', $names)]);
            }
        });
    }

    /**
     * @return list<Tag> alphabetically
     */
    public function forThread(int $threadId): array
    {
        return array_map(Tag::fromRow(...), $this->db->select(
            'SELECT t.* FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name_key',
            [$threadId],
        ));
    }

    public function find(int $id): ?Tag
    {
        $row = $this->db->first('SELECT * FROM tags WHERE id = ?', [$id]);
        return $row === null ? null : Tag::fromRow($row);
    }

    public function findByName(string $name): ?Tag
    {
        $row = $this->db->first('SELECT * FROM tags WHERE name_key = ?', [self::key($this->clean($name))]);
        return $row === null ? null : Tag::fromRow($row);
    }

    /**
     * The most used tags among the threads the visitor may read, with those
     * counts, alphabetically. With $startsWith, only tags beginning with it.
     *
     * Counting means reading every tagged thread in those forums, so results
     * are kept for a few minutes per set of readable forums. Renaming or
     * deleting a tag shows at once; new counts may take that long.
     *
     * @param list<int> $nodeIds forums whose threads the visitor may read
     * @return list<Tag>
     */
    public function popular(array $nodeIds, int $limit = 100, string $startsWith = ''): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $prefix = self::key($this->clean($startsWith));
        $key = 'tags.popular.' . Value::int($this->cache->get(self::VERSION_KEY, 0)) . '.'
            . hash('xxh128', implode(',', $nodeIds) . '|' . $limit . '|' . $prefix);
        $rows = $this->cache->remember($key, Duration::fromSeconds(self::CACHE_SECONDS), function () use ($nodeIds, $limit, $prefix): array {
            $filter = '';
            $bindings = [$nodeIds];
            if ($prefix !== '') {
                $filter = " AND g.name_key LIKE ? ESCAPE '!'";
                $bindings[] = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
            return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'use_count' => (int) $row['use_count']], $this->db->select(
                "SELECT g.id, g.name, COUNT(*) AS use_count FROM thread_tags tt
                 INNER JOIN threads t ON t.id = tt.thread_id
                 INNER JOIN tags g ON g.id = tt.tag_id
                 WHERE t.state = 'visible' AND t.node_id IN (?){$filter}
                 GROUP BY g.id, g.name ORDER BY use_count DESC, g.id LIMIT " . max(1, $limit),
                $bindings,
            ));
        });
        $tags = array_map(Tag::fromRow(...), $rows);
        usort($tags, static fn (Tag $a, Tag $b): int => strnatcasecmp($a->name, $b->name));
        return $tags;
    }

    /**
     * Threads with the tag that the visitor may see, most recently active
     * first (sunk ones by when they were started).
     *
     * @param list<int> $nodeIds forums whose threads the visitor may read
     * @return array{rows: list<array<string, scalar|null>>, total: int}
     */
    public function threads(Tag $tag, array $nodeIds, int $page, int $perPage): array
    {
        if ($nodeIds === []) {
            return ['rows' => [], 'total' => 0];
        }
        $where = "tt.tag_id = ? AND t.state = 'visible' AND t.node_id IN (?)";
        return [
            'rows' => $this->db->select(
                "SELECT t.* FROM thread_tags tt INNER JOIN threads t ON t.id = tt.thread_id WHERE {$where}
                 ORDER BY t.bumped_at DESC, t.id DESC LIMIT " . $perPage . ' OFFSET ' . max(0, ($page - 1) * $perPage),
                [$tag->id, $nodeIds],
            ),
            'total' => (int) $this->db->scalar("SELECT COUNT(*) FROM thread_tags tt INNER JOIN threads t ON t.id = tt.thread_id WHERE {$where}", [$tag->id, $nodeIds]),
        ];
    }

    /**
     * Whether any visible thread in the given forums carries the tag.
     *
     * @param list<int> $nodeIds
     */
    public function hasThreadsIn(Tag $tag, array $nodeIds): bool
    {
        return $nodeIds !== [] && $this->db->scalar(
            "SELECT 1 FROM thread_tags tt INNER JOIN threads t ON t.id = tt.thread_id WHERE tt.tag_id = ? AND t.state = 'visible' AND t.node_id IN (?) LIMIT 1",
            [$tag->id, $nodeIds],
        ) !== null;
    }

    public function isFollowing(int $userId, int $tagId): bool
    {
        return $userId > 0 && $this->db->scalar('SELECT 1 FROM tag_watches WHERE user_id = ? AND tag_id = ?', [$userId, $tagId]) !== null;
    }

    public function follow(int $userId, int $tagId, bool $follow): void
    {
        if ($follow) {
            $this->db->insertIgnore('tag_watches', ['user_id' => $userId, 'tag_id' => $tagId, 'created_at' => $this->clock->timestamp()], ['user_id', 'tag_id']);
        } else {
            $this->db->delete('tag_watches', ['user_id' => $userId, 'tag_id' => $tagId]);
        }
    }

    /**
     * @return list<Tag>
     */
    public function followedBy(int $userId): array
    {
        return array_map(Tag::fromRow(...), $this->db->select(
            'SELECT t.* FROM tag_watches w INNER JOIN tags t ON t.id = w.tag_id WHERE w.user_id = ? ORDER BY t.name_key',
            [$userId],
        ));
    }

    /**
     * Members following any of the thread's tags, with the tag that brought them.
     *
     * @return array<int, string> user id => tag name
     */
    public function followersOfThread(int $threadId): array
    {
        $followers = [];
        foreach ($this->db->select(
            'SELECT w.user_id, t.name FROM thread_tags tt INNER JOIN tag_watches w ON w.tag_id = tt.tag_id INNER JOIN tags t ON t.id = tt.tag_id
             WHERE tt.thread_id = ? ORDER BY t.name_key',
            [$threadId],
        ) as $row) {
            $followers[(int) $row['user_id']] ??= (string) $row['name'];
        }
        return $followers;
    }

    /** A merged thread's tags go to the thread that received its posts. */
    public function moveTags(int $fromThreadId, int $toThreadId): void
    {
        $rows = $this->db->select('SELECT * FROM thread_tags WHERE thread_id = ?', [$fromThreadId]);
        foreach ($rows as $row) {
            $this->db->insertIgnore('thread_tags', [
                'thread_id' => $toThreadId,
                'tag_id' => (int) $row['tag_id'],
                'user_id' => (int) $row['user_id'],
                'created_at' => (int) $row['created_at'],
            ], ['thread_id', 'tag_id']);
        }
        $this->db->delete('thread_tags', ['thread_id' => $fromThreadId]);
        $this->recount(array_map(static fn (array $row): int => (int) $row['tag_id'], $rows));
    }

    /** Removes a thread's tags (the thread is being removed for good). */
    public function detachThread(int $threadId): void
    {
        $tagIds = array_map(intval(...), $this->db->column('SELECT tag_id FROM thread_tags WHERE thread_id = ?', [$threadId]));
        $this->db->delete('thread_tags', ['thread_id' => $threadId]);
        $this->recount($tagIds);
    }

    /**
     * @return array{rows: list<array<string, scalar|null>>, total: int} every tag, for administrators
     */
    public function adminList(string $search, int $page, int $perPage): array
    {
        $where = '1 = 1';
        $bindings = [];
        $search = self::key($this->clean($search));
        if ($search !== '') {
            $where = "t.name_key LIKE ? ESCAPE '!'";
            $bindings[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }
        return [
            'rows' => $this->db->select(
                "SELECT t.*, (SELECT COUNT(*) FROM tag_watches w WHERE w.tag_id = t.id) AS followers FROM tags t WHERE {$where}
                 ORDER BY t.use_count DESC, t.name_key LIMIT " . $perPage . ' OFFSET ' . max(0, ($page - 1) * $perPage),
                $bindings,
            ),
            'total' => (int) $this->db->scalar("SELECT COUNT(*) FROM tags t WHERE {$where}", $bindings),
        ];
    }

    /**
     * Renames a tag. When another tag already has the new name (in any
     * spelling), the two are merged: threads and followers move to it.
     *
     * @return Tag the tag that now carries the name
     */
    public function rename(Tag $tag, string $newName): Tag
    {
        $name = $this->clean($newName);
        $this->assertValid($name);
        return $this->db->transaction(function (Connection $db) use ($tag, $name): Tag {
            $existing = $this->findByName($name);
            if ($existing === null || $existing->id === $tag->id) {
                $db->update('tags', ['name' => $name, 'name_key' => self::key($name)], ['id' => $tag->id]);
                $this->forgetLists();
                return $this->find($tag->id) ?? $tag;
            }
            foreach ($db->select('SELECT * FROM thread_tags WHERE tag_id = ?', [$tag->id]) as $row) {
                $db->insertIgnore('thread_tags', ['thread_id' => (int) $row['thread_id'], 'tag_id' => $existing->id, 'user_id' => (int) $row['user_id'], 'created_at' => (int) $row['created_at']], ['thread_id', 'tag_id']);
            }
            foreach ($db->select('SELECT * FROM tag_watches WHERE tag_id = ?', [$tag->id]) as $row) {
                $db->insertIgnore('tag_watches', ['user_id' => (int) $row['user_id'], 'tag_id' => $existing->id, 'created_at' => (int) $row['created_at']], ['user_id', 'tag_id']);
            }
            $this->delete($tag);
            $this->recount([$existing->id]);
            return $this->find($existing->id) ?? $existing;
        });
    }

    /** Removes a tag from every thread, with its followers. */
    public function delete(Tag $tag): void
    {
        $this->db->transaction(function (Connection $db) use ($tag): void {
            $db->delete('thread_tags', ['tag_id' => $tag->id]);
            $db->delete('tag_watches', ['tag_id' => $tag->id]);
            $db->delete('tags', ['id' => $tag->id]);
        });
        $this->forgetLists();
    }

    /** Tags no thread uses and nobody follows, a day after they were last used. */
    public function pruneUnused(): int
    {
        return $this->db->execute(
            'DELETE FROM tags WHERE use_count = 0 AND created_at < ? AND last_used_at < ? AND NOT EXISTS (SELECT 1 FROM tag_watches w WHERE w.tag_id = tags.id)',
            [$this->clock->timestamp() - 86_400, $this->clock->timestamp() - 86_400],
        );
    }

    /** Recomputes every tag's thread count (maintenance). */
    public function recountAll(): void
    {
        $this->db->execute('UPDATE tags SET use_count = (SELECT COUNT(*) FROM thread_tags WHERE thread_tags.tag_id = tags.id)');
    }

    /**
     * @param list<string> $names
     * @return bool whether anything changed
     */
    private function apply(int $threadId, int $userId, array $names): bool
    {
        $now = $this->clock->timestamp();
        return $this->db->transaction(function (Connection $db) use ($threadId, $userId, $names, $now): bool {
            $currentIds = array_map(intval(...), $db->column('SELECT tag_id FROM thread_tags WHERE thread_id = ?', [$threadId]));
            $wantedIds = array_map(fn (string $name): int => $this->findOrCreate($name, $now), $names);
            $removed = array_values(array_diff($currentIds, $wantedIds));
            $added = array_values(array_diff($wantedIds, $currentIds));
            if ($removed !== []) {
                $db->execute('DELETE FROM thread_tags WHERE thread_id = ? AND tag_id IN (?)', [$threadId, $removed]);
            }
            foreach ($added as $tagId) {
                $db->insertIgnore('thread_tags', ['thread_id' => $threadId, 'tag_id' => $tagId, 'user_id' => $userId, 'created_at' => $now], ['thread_id', 'tag_id']);
            }
            if ($added !== []) {
                $db->execute('UPDATE tags SET last_used_at = ? WHERE id IN (?)', [$now, $added]);
            }
            $this->recount([...$removed, ...$added]);
            return $removed !== [] || $added !== [];
        });
    }

    /**
     * @param list<int> $tagIds
     */
    private function recount(array $tagIds): void
    {
        $tagIds = array_values(array_unique($tagIds));
        if ($tagIds !== []) {
            $this->db->execute('UPDATE tags SET use_count = (SELECT COUNT(*) FROM thread_tags WHERE thread_tags.tag_id = tags.id) WHERE id IN (?)', [$tagIds]);
        }
    }

    private function findOrCreate(string $name, int $now): int
    {
        $key = self::key($name);
        $this->db->insertIgnore('tags', ['name' => $name, 'name_key' => $key, 'use_count' => 0, 'created_at' => $now, 'last_used_at' => $now], ['name_key']);
        return (int) ($this->db->scalar('SELECT id FROM tags WHERE name_key = ?', [$key]) ?? throw new \LogicException('Tag vanished.'));
    }

    private function forgetLists(): void
    {
        $this->cache->set(self::VERSION_KEY, Value::int($this->cache->get(self::VERSION_KEY, 0)) + 1);
    }

    private function clean(string $raw): string
    {
        return Str::squish(Str::clean($raw, multiline: false));
    }

    /** Whether a name (cleaned as tags are) may be a tag: its length, and letters, digits and a few signs. */
    public static function isValid(string $name): bool
    {
        $length = mb_strlen($name);
        return $length >= self::MIN_LENGTH && $length <= self::MAX_LENGTH && preg_match(self::PATTERN, $name) === 1;
    }

    private function assertValid(string $name): void
    {
        if (!self::isValid($name)) {
            throw new ValidationException(['tags' => Runtime::translator()->get('tags.invalid', ['tag' => $name, 'min' => self::MIN_LENGTH, 'max' => self::MAX_LENGTH])]);
        }
    }

    /** What tells tags apart: "PHP" and "php" are one tag. */
    public static function key(string $name): string
    {
        return mb_strtolower($name);
    }
}
