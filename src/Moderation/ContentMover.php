<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Announcements;
use Inferno\Forum\Articles;
use Inferno\Forum\ContentState;
use Inferno\Forum\FeaturedThreads;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\QuestionService;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadEvents;
use Inferno\Forum\ThreadMaintenance;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadType;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Search\SearchIndexer;
use Inferno\Support\Str;
use Inferno\View\Runtime;
use Inferno\Webhook\ContentChanges;
use Inferno\Website\WebsitePages;

/**
 * Merging threads, and moving posts into another thread or a new one.
 *
 * Every message keeps its visibility: posts leaving a thread that awaits
 * approval or is deleted take that state with them, so moving never makes
 * anything public. Each thread involved then starts with its oldest visible
 * post, and positions, counters, member statistics, solutions and the search
 * index are repaired in the same transaction. A thread left without posts is
 * removed: its address redirects to the thread that received them, and its
 * watchers, tags, votes, views and (if the receiving thread has none) its
 * poll and its answers to the forum's fields go along.
 */
final readonly class ContentMover
{
    /** The most threads or posts one action takes, which bounds the work of a request. */
    public const int MAX_ITEMS = 200;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ForumPolicy $policy,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private ThreadMaintenance $maintenance,
        private SearchIndexer $search,
        private QuestionService $questions,
        private SuggestionService $suggestions,
        private ModerationLog $log,
        private TagService $tags,
        private ThreadEvents $events,
        private Announcements $announcements,
        private Articles $articles,
        private ThreadFieldValues $fields,
        private FeaturedThreads $featured,
        private WebsitePages $pages,
        private ContentChanges $changes,
    ) {
    }

    /**
     * Moves every post of the source threads into the target thread.
     *
     * @param list<Thread> $sources
     * @return int number of threads merged into the target
     */
    public function mergeThreads(Visitor $visitor, Thread $target, array $sources): int
    {
        $sources = array_values(array_filter($sources, static fn (Thread $t): bool => $t->id !== $target->id));
        if ($sources === []) {
            throw new ValidationException(['target' => $this->t('moderation.error_merge_nothing')]);
        }
        if ($target->state !== ContentState::Visible) {
            throw new ValidationException(['target' => $this->t('moderation.error_merge_target')]);
        }
        foreach ([$target, ...array_slice($sources, 0, self::MAX_ITEMS)] as $thread) {
            $this->authorize($visitor, $thread);
        }
        $sources = array_slice($sources, 0, self::MAX_ITEMS);

        $this->db->transaction(function (Connection $db) use ($visitor, $target, $sources): void {
            $moves = [];
            foreach ($sources as $source) {
                $moves[$source->id] = array_map(intval(...), $db->column('SELECT id FROM posts WHERE thread_id = ?', [$source->id]));
            }
            $this->transfer($sources, $moves, $target, newTarget: false);
            $this->log->record($visitor, 'thread_merge', 'thread', $target->id, $target->title, $target->userId, [
                'count' => count($sources),
                'from' => mb_substr(implode(' · ', array_map(static fn (Thread $t): string => $t->title, $sources)), 0, 1000),
            ]);
            $this->events->record($target->id, 'merge', $visitor->id, ['threads' => array_map(static fn (Thread $t): array => [
                'title' => $t->title,
                'node_id' => $t->nodeId,
                'visible' => $t->state === ContentState::Visible,
            ], $sources)]);
        });
        $this->nodes->forget();
        return count($sources);
    }

    /**
     * Moves posts of one thread into another existing thread.
     *
     * @param list<int> $postIds
     * @return list<int> the ids of the posts moved, oldest first
     */
    public function movePosts(Visitor $visitor, Thread $source, array $postIds, Thread $target): array
    {
        if ($target->id === $source->id) {
            throw new ValidationException(['target_url' => $this->t('moderation.error_same_thread')]);
        }
        $this->authorize($visitor, $source);
        $this->authorize($visitor, $target);
        $ids = $this->selectable($visitor, $source, $postIds);

        $this->db->transaction(function () use ($visitor, $source, $ids, $target): void {
            $this->assertSomethingVisibleLeft($source, $ids);
            $visible = $this->readableCount($source, $ids);
            $removed = $this->transfer([$source], [$source->id => $ids], $target, newTarget: false);
            $this->log->record($visitor, 'post_move', 'thread', $target->id, $target->title, $target->userId, [
                'from' => $source->title,
                'count' => count($ids),
            ]);
            $moved = ['count' => count($ids), 'visible' => $visible];
            $this->events->record($target->id, 'posts_in', $visitor->id, [...$moved, ...$this->pointer($source)]);
            if (!isset($removed[$source->id])) {
                $this->events->record($source->id, 'posts_out', $visitor->id, [...$moved, ...$this->pointer($target)]);
            }
        });
        $this->nodes->forget();
        return $ids;
    }

    /**
     * Moves posts of one thread into a new thread, which starts with the
     * oldest of them.
     *
     * @param list<int> $postIds
     */
    public function splitPosts(Visitor $visitor, Thread $source, array $postIds, Node $node, string $title): Thread
    {
        $this->authorize($visitor, $source);
        if ($node->type !== NodeType::Forum || !$this->policy->canMoveContent($visitor, $node->id)) {
            throw new ForbiddenException();
        }
        $title = Str::squish(Str::clean($title, multiline: false));
        if (Str::length($title) < 3 || Str::length($title) > 150) {
            throw new ValidationException(['title' => $this->t('moderation.error_title')]);
        }
        $ids = $this->selectable($visitor, $source, $postIds);
        $first = $source->state === ContentState::Visible
            ? $this->db->first("SELECT user_id, username, created_at FROM posts WHERE id IN (?) AND state = 'visible' ORDER BY created_at, id LIMIT 1", [$ids])
            : null;
        if ($first === null) {
            // A new thread needs a visible post to start with.
            throw new ValidationException(['ids' => $this->t('moderation.error_split_hidden')]);
        }

        $thread = $this->db->transaction(function (Connection $db) use ($visitor, $source, $ids, $node, $title, $first): Thread {
            $this->assertSomethingVisibleLeft($source, $ids);
            $type = $node->mode->typeFor(ThreadType::Discussion);
            $threadId = $db->insert('threads', [
                'node_id' => $node->id,
                'thread_type' => $type->value,
                'suggestion_status' => SuggestionStatus::initial($type),
                'user_id' => (int) $first['user_id'],
                'username' => (string) $first['username'],
                'title' => $title,
                'created_at' => (int) $first['created_at'],
                'last_post_at' => (int) $first['created_at'],
                'bumped_at' => (int) $first['created_at'],
                'last_post_user_id' => (int) $first['user_id'],
                'last_post_username' => (string) $first['username'],
                'state' => ContentState::Visible->value,
            ]);
            $new = $this->threads->find($threadId) ?? throw new \LogicException('Thread vanished during creation.');
            $visible = $this->readableCount($source, $ids);
            $removed = $this->transfer([$source], [$source->id => $ids], $new, newTarget: true);
            $this->log->record($visitor, 'thread_split', 'thread', $threadId, $title, (int) $first['user_id'], [
                'from' => $source->title,
                'count' => count($ids),
            ]);
            $moved = ['count' => count($ids), 'visible' => $visible];
            $this->events->record($threadId, 'split', $visitor->id, [...$moved, ...$this->pointer($source)]);
            if (!isset($removed[$source->id])) {
                $this->events->record($source->id, 'posts_out', $visitor->id, [...$moved, ...$this->pointer($new), 'new' => true]);
            }
            return $this->threads->find($threadId) ?? $new;
        });
        $this->nodes->forget();
        $this->changes->threadCreated($thread);
        return $thread;
    }

    /**
     * How many of the posts readers of the thread could see.
     *
     * @param list<int> $ids
     */
    private function readableCount(Thread $thread, array $ids): int
    {
        if ($thread->state !== ContentState::Visible) {
            return 0;
        }
        $count = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $count += (int) $this->db->scalar("SELECT COUNT(*) FROM posts WHERE id IN (?) AND state = 'visible'", [$chunk]);
        }
        return $count;
    }

    /**
     * What a thread event keeps of the other thread, so that it can still be
     * named once that thread is gone.
     *
     * @return array{thread_id: int, title: string, node_id: int, open: bool}
     */
    private function pointer(Thread $thread): array
    {
        return ['thread_id' => $thread->id, 'title' => $thread->title, 'node_id' => $thread->nodeId, 'open' => $thread->state === ContentState::Visible];
    }

    /**
     * The posts of the source thread among $postIds that the visitor can see.
     *
     * @param list<int> $postIds
     * @return list<int> oldest first
     */
    private function selectable(Visitor $visitor, Thread $source, array $postIds): array
    {
        $states = array_map(static fn (ContentState $s): string => $s->value, $this->policy->visibleStates($visitor, $source->nodeId));
        $ids = $postIds === [] ? [] : array_map(intval(...), $this->db->column(
            'SELECT id FROM posts WHERE thread_id = ? AND id IN (?) AND state IN (?) ORDER BY created_at, id',
            [$source->id, array_slice($postIds, 0, self::MAX_ITEMS), $states],
        ));
        if ($ids === []) {
            throw new ValidationException(['ids' => $this->t('moderation.nothing_selected')]);
        }
        return $ids;
    }

    /**
     * A thread keeps at least one visible post, or loses all of them: one left
     * with only hidden posts would have nothing to start with.
     *
     * @param list<int> $ids
     */
    private function assertSomethingVisibleLeft(Thread $source, array $ids): void
    {
        $total = (int) $this->db->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$source->id]);
        $visible = (int) $this->db->scalar("SELECT COUNT(*) FROM posts WHERE thread_id = ? AND state = 'visible'", [$source->id]);
        $movingVisible = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $movingVisible += (int) $this->db->scalar("SELECT COUNT(*) FROM posts WHERE id IN (?) AND state = 'visible'", [$chunk]);
        }
        if ($total > count($ids) && $visible === $movingVisible) {
            throw new ValidationException(['ids' => $this->t('moderation.error_hidden_left', ['title' => $source->title])]);
        }
    }

    /**
     * Moves the given posts of each source into the target and repairs
     * everything derived from them. Runs inside the caller's transaction.
     *
     * @param list<Thread> $sources
     * @param array<int, list<int>> $moves source thread id => ids of its posts to move
     * @return array<int, true> the threads left without posts, which are gone now
     * @phpstan-impure
     */
    private function transfer(array $sources, array $moves, Thread $target, bool $newTarget): array
    {
        $db = $this->db;
        $threadIds = array_values(array_unique([$target->id, ...array_map(static fn (Thread $t): int => $t->id, $sources)]));
        // Wait for replies being posted to these threads right now, then work on fresh rows.
        $db->execute('UPDATE threads SET view_count = view_count WHERE id IN (?)', [$threadIds]);
        $before = [];
        foreach ($threadIds as $id) {
            $before[$id] = $this->threads->find($id) ?? throw new ForbiddenException();
            if (!$newTarget || $id !== $target->id) {
                $this->changes->thread($before[$id], 'posts');
            }
        }
        $target = $before[$target->id];
        $moved = array_merge(...array_values($moves));
        $openings = array_map(static fn (Thread $t): int => $t->firstPostId, array_filter($before, fn (Thread $t): bool => $this->fields->haveTexts($t->id)));

        // Member statistics are compared before and after, so every change of
        // thread, forum, state or starter is accounted for exactly once.
        $existing = $newTarget ? array_values(array_diff($threadIds, [$target->id])) : $threadIds;
        $messagesBefore = $this->countedMessages($moved);
        $threadsBefore = $this->countedThreads($existing);
        foreach ($existing as $id) {
            if ($before[$id]->state === ContentState::Visible) {
                $this->questions->threadVisibilityChanged($before[$id], -1);
            }
        }

        foreach ($sources as $source) {
            $source = $before[$source->id];
            $ids = $moves[$source->id] ?? [];
            foreach (array_chunk($ids, 500) as $chunk) {
                if ($source->state !== ContentState::Visible) {
                    $this->carryThreadState($source, $chunk);
                }
                $db->execute('UPDATE posts SET thread_id = ? WHERE id IN (?)', [$target->id, $chunk]);
            }
            if ($source->solutionPostId !== 0 && in_array($source->solutionPostId, $ids, true)) {
                $db->update('threads', ['solution_post_id' => 0], ['id' => $source->id]);
            }
        }

        $removed = [];
        foreach ($before as $id => $thread) {
            if ((int) $db->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ?', [$id]) === 0) {
                $this->removeEmptyThread($thread, $target);
                $removed[$id] = true;
                continue;
            }
            $this->maintenance->rebuildPositions($id);
            $this->maintenance->rebuildCounters($id);
            $this->syncStarter($id);
            $this->search->syncThread($this->threads->find($id) ?? $thread);
        }
        // What a thread says is found with the post that opens it, which may be another one now.
        foreach ($openings as $threadId => $postId) {
            $current = $this->threads->find((int) $db->scalar('SELECT thread_id FROM posts WHERE id = ?', [$postId]));
            if ($current !== null) {
                $this->search->updatePost($postId, $current);
            }
            $thread = $this->threads->find(isset($removed[$threadId]) ? $target->id : $threadId);
            if ($thread !== null && $thread->firstPostId !== $postId) {
                $this->search->updateOpening($thread);
            }
        }
        foreach (array_unique(array_map(static fn (Thread $t): int => $t->nodeId, $before)) as $nodeId) {
            $this->nodes->rebuildCounters($nodeId);
        }

        $this->applyDelta('message_count', $messagesBefore, $this->countedMessages($moved));
        $this->applyDelta('thread_count', $threadsBefore, $this->countedThreads($threadIds));
        foreach ($threadIds as $id) {
            $after = isset($removed[$id]) ? null : $this->threads->find($id);
            if ($after !== null && $after->state === ContentState::Visible) {
                $this->questions->threadVisibilityChanged($after, +1);
            }
            if ($after !== null) {
                $this->suggestions->settle($before[$id], $id, keptItsPosts: $id === $target->id);
            }
        }
        return $removed;
    }

    /**
     * Posts that were hidden together with their thread stay hidden on their
     * own: they take the thread's state (and its deletion record).
     *
     * @param list<int> $postIds
     */
    private function carryThreadState(Thread $thread, array $postIds): void
    {
        $carried = array_map(intval(...), $this->db->column("SELECT id FROM posts WHERE id IN (?) AND state = 'visible'", [$postIds]));
        if ($carried === []) {
            return;
        }
        $this->db->execute('UPDATE posts SET state = ? WHERE id IN (?)', [$thread->state->value, $carried]);
        if ($thread->state !== ContentState::Deleted) {
            return;
        }
        $entry = $this->db->first("SELECT user_id, username, reason, deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$thread->id]);
        foreach ($carried as $postId) {
            $this->db->upsert('deletion_log', [
                'content_type' => 'post',
                'content_id' => $postId,
                'user_id' => (int) ($entry['user_id'] ?? 0),
                'username' => (string) ($entry['username'] ?? ''),
                'reason' => (string) ($entry['reason'] ?? ''),
                'deleted_at' => (int) ($entry['deleted_at'] ?? $this->clock->timestamp()),
            ], ['content_type', 'content_id']);
        }
    }

    /** The thread's starter and start time follow its first post, and with the start a sunk thread's place in lists. */
    private function syncStarter(int $threadId): void
    {
        $first = $this->db->first(
            'SELECT p.user_id, p.username, p.created_at, t.is_sunk FROM threads t INNER JOIN posts p ON p.id = t.first_post_id WHERE t.id = ?',
            [$threadId],
        );
        if ($first !== null) {
            $startedAt = (int) $first['created_at'];
            $this->db->update('threads', [
                'user_id' => (int) $first['user_id'],
                'username' => (string) $first['username'],
                'created_at' => $startedAt,
                ...($first['is_sunk'] ? ['bumped_at' => $startedAt] : []),
            ], ['id' => $threadId]);
        }
    }

    /**
     * Members kept from replying to a merged thread stay kept from replying
     * to the thread it went into; where both banned a member, the ban that
     * lasts longer applies.
     */
    private function carryReplyBans(int $threadId, int $successorId): void
    {
        $existing = $this->db->keyed('SELECT user_id, expires_at FROM thread_reply_bans WHERE thread_id = ?', [$successorId]);
        foreach ($this->db->select('SELECT * FROM thread_reply_bans WHERE thread_id = ?', [$threadId]) as $ban) {
            $userId = (int) $ban['user_id'];
            $expiresAt = (int) $ban['expires_at'];
            $current = isset($existing[$userId]) ? (int) $existing[$userId]['expires_at'] : null;
            if ($current !== null && ($current === 0 || ($expiresAt !== 0 && $expiresAt <= $current))) {
                continue;
            }
            $this->db->upsert('thread_reply_bans', [...$ban, 'thread_id' => $successorId], ['thread_id', 'user_id']);
        }
        $this->db->delete('thread_reply_bans', ['thread_id' => $threadId]);
    }

    /**
     * Removes a thread whose posts all went to $successor. Its address,
     * watchers, tags, votes, alerts, views and poll are handed on rather than lost.
     */
    private function removeEmptyThread(Thread $thread, Thread $successor): void
    {
        $db = $this->db;
        foreach ($db->select('SELECT user_id, notify_email, created_at FROM thread_watches WHERE thread_id = ?', [$thread->id]) as $watch) {
            $db->insertIgnore('thread_watches', [
                'user_id' => (int) $watch['user_id'],
                'thread_id' => $successor->id,
                'notify_email' => (bool) $watch['notify_email'],
                'created_at' => (int) $watch['created_at'],
            ], ['user_id', 'thread_id']);
        }
        if ((int) $db->scalar('SELECT COUNT(*) FROM polls WHERE thread_id = ?', [$thread->id]) > 0) {
            if ((int) $db->scalar('SELECT COUNT(*) FROM polls WHERE thread_id = ?', [$successor->id]) === 0) {
                foreach (['polls', 'poll_options', 'poll_votes'] as $table) {
                    $db->execute("UPDATE {$table} SET thread_id = ? WHERE thread_id = ?", [$successor->id, $thread->id]);
                }
                $db->update('threads', ['has_poll' => true], ['id' => $successor->id]);
            } else {
                foreach (['poll_votes', 'poll_options', 'polls'] as $table) {
                    $db->delete($table, ['thread_id' => $thread->id]);
                }
            }
        }
        $this->tags->moveTags($thread->id, $successor->id);
        $this->carryReplyBans($thread->id, $successor->id);
        $this->announcements->carry($thread->id, $successor->id);
        $this->featured->carry($thread->id, $successor->id);
        $this->pages->carry($thread->id, $successor->id);
        $this->suggestions->carry($thread, $successor->id);
        $this->articles->carry($thread, $successor->id);
        $this->fields->carry($thread->id, $successor->id);
        // Changes planned for the thread and its own history end with it; the
        // thread it went into records the merge.
        $db->delete('thread_schedules', ['thread_id' => $thread->id]);
        $db->delete('thread_events', ['thread_id' => $thread->id]);
        $db->execute("UPDATE alerts SET content_id = ? WHERE content_type = 'thread' AND content_id = ?", [$successor->id, $thread->id]);
        $db->execute('UPDATE threads SET view_count = view_count + ? WHERE id = ?', [$thread->viewCount, $successor->id]);
        $db->delete('thread_reads', ['thread_id' => $thread->id]);
        $db->delete('thread_watches', ['thread_id' => $thread->id]);
        $db->execute("DELETE FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$thread->id]);
        // Older addresses that led here now lead on, so redirects never chain.
        $db->execute('UPDATE thread_redirects SET target_thread_id = ? WHERE target_thread_id = ?', [$successor->id, $thread->id]);
        $db->upsert('thread_redirects', [
            'thread_id' => $thread->id,
            'target_thread_id' => $successor->id,
            'created_at' => $this->clock->timestamp(),
        ], ['thread_id']);
        $this->search->removeThread($thread->id);
        $db->delete('threads', ['id' => $thread->id]);
    }

    /**
     * Messages that count towards members' statistics: visible posts in
     * visible threads of forums that count messages.
     *
     * @param list<int> $postIds
     * @return array<int, int> user id => messages
     */
    private function countedMessages(array $postIds): array
    {
        $counts = [];
        foreach (array_chunk($postIds, 500) as $chunk) {
            $rows = $this->db->pairs(
                "SELECT p.user_id, COUNT(*) FROM posts p
                 INNER JOIN threads t ON t.id = p.thread_id INNER JOIN nodes n ON n.id = t.node_id
                 WHERE p.id IN (?) AND p.user_id > 0 AND p.state = 'visible' AND t.state = 'visible' AND n.count_messages = 1
                 GROUP BY p.user_id",
                [$chunk],
            );
            foreach ($rows as $userId => $count) {
                $counts[(int) $userId] = ($counts[(int) $userId] ?? 0) + (int) $count;
            }
        }
        return $counts;
    }

    /**
     * @param list<int> $threadIds
     * @return array<int, int> user id => visible threads started
     */
    private function countedThreads(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $rows = $this->db->pairs(
            "SELECT user_id, COUNT(*) FROM threads WHERE id IN (?) AND user_id > 0 AND state = 'visible' GROUP BY user_id",
            [$threadIds],
        );
        $counts = [];
        foreach ($rows as $userId => $count) {
            $counts[(int) $userId] = (int) $count;
        }
        return $counts;
    }

    /**
     * @param 'message_count'|'thread_count' $column
     * @param array<int, int> $before
     * @param array<int, int> $after
     */
    private function applyDelta(string $column, array $before, array $after): void
    {
        foreach (array_keys($before + $after) as $userId) {
            $delta = ($after[$userId] ?? 0) - ($before[$userId] ?? 0);
            if ($delta !== 0) {
                $this->db->execute(
                    "UPDATE users SET {$column} = CASE WHEN {$column} + ? < 0 THEN 0 ELSE {$column} + ? END WHERE id = ?",
                    [$delta, $delta, $userId],
                );
            }
        }
    }

    private function authorize(Visitor $visitor, Thread $thread): void
    {
        if (!$this->policy->canMoveContent($visitor, $thread->nodeId) || !$this->policy->canViewThread($visitor, $thread)) {
            throw new ForbiddenException();
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function t(string $key, array $arguments = []): string
    {
        return Runtime::translator()->get($key, $arguments);
    }
}
