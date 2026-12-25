<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\ActingMember;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Poll\PollInput;
use Inferno\Support\LocalTime;
use Inferno\Support\Logger;
use Inferno\View\Runtime;
use Throwable;

/**
 * Threads written now and published later. A thread is checked when it is
 * scheduled as one started then would be, and it is started as its author
 * when its time comes: by the background tasks, or by whoever opens its
 * forum first. Publishing uses the rights the author has then; a thread its
 * author may no longer start is kept with the reason, and the author is
 * told.
 *
 * Authors manage their own scheduled threads; so does whoever may edit any
 * post in the forum a thread is scheduled for.
 */
final readonly class ScheduledThreads
{
    /** Scheduled threads a member can have at once. */
    public const int PER_MEMBER = 25;

    /** The soonest a thread can be scheduled for, in seconds from now. */
    public const int MIN_LEAD = 60;

    public const int MAX_DAYS = 365;

    /** Due threads a forum publishes when it is opened; the background tasks publish the rest. */
    private const int CATCH_UP = 10;

    private const string SELECT = 'SELECT s.*, n.title AS forum_title,
            u.id AS author_id, u.username AS author_username, u.avatar_version AS author_avatar_version, g.style AS author_style
        FROM scheduled_threads s
        LEFT JOIN nodes n ON n.id = s.node_id
        LEFT JOIN users u ON u.id = s.user_id
        LEFT JOIN user_groups g ON g.id = u.primary_group_id';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private PostingService $posting,
        private ForumPolicy $policy,
        private NodeRepository $nodes,
        private PostRepository $posts,
        private ActingMember $acting,
        private AlertService $alerts,
        private AttachmentService $attachments,
        private ModerationLog $log,
        private Logger $logger,
        private ContentTranslations $translations,
    ) {
    }

    public function find(int $id): ?ScheduledThread
    {
        $row = $this->db->first(self::SELECT . ' WHERE s.id = ?', [$id]);
        return $row !== null ? $this->scheduled($row) : null;
    }

    /** Its author as they would publish it now; null when the account can no longer act. */
    public function author(ScheduledThread $scheduled): ?Visitor
    {
        return $this->acting->visitor($scheduled->userId, $scheduled->ip);
    }

    /** Its author, or whoever may edit any post in its forum. */
    public function canManage(Visitor $visitor, ScheduledThread $scheduled): bool
    {
        if ($visitor->isGuest) {
            return false;
        }
        return $scheduled->userId === $visitor->id
            || ($visitor->can(Permission::ViewNode, $scheduled->nodeId) && $visitor->can(Permission::ModEditAny, $scheduled->nodeId));
    }

    /**
     * The scheduled threads a visitor manages, soonest first; with $nodeId,
     * only those for that forum.
     *
     * @return list<ScheduledThread>
     */
    public function forVisitor(Visitor $visitor, int $nodeId = 0, int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = $this->scope($visitor, $nodeId);
        if ($where === null) {
            return [];
        }
        return array_map($this->scheduled(...), $this->db->select(
            self::SELECT . " WHERE {$where} ORDER BY s.publish_at, s.id LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        ));
    }

    public function countForVisitor(Visitor $visitor, int $nodeId = 0): int
    {
        [$where, $params] = $this->scope($visitor, $nodeId);
        return $where === null ? 0 : (int) $this->db->scalar("SELECT COUNT(*) FROM scheduled_threads s WHERE {$where}", $params);
    }

    /** How many threads a member has scheduled. */
    public function countFor(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM scheduled_threads WHERE user_id = ?', [$userId]);
    }

    /**
     * The time a date and time field asks for, in the visitor's time zone,
     * when a thread can be scheduled for it.
     *
     * @throws ValidationException for the field publish_at
     */
    public function checkTime(string $when): int
    {
        $translator = Runtime::translator();
        $now = $this->clock->timestamp();
        $at = LocalTime::parse($when);
        $error = match (true) {
            $at === null => $translator->get('scheduled.error_time'),
            $at < $now + self::MIN_LEAD => $translator->get('scheduled.error_soon'),
            $at > $now + self::MAX_DAYS * 86_400 => $translator->get('scheduled.error_far', ['days' => self::MAX_DAYS]),
            default => null,
        };
        if ($error !== null) {
            throw new ValidationException(['publish_at' => $error]);
        }
        return $at;
    }

    /**
     * Keeps a new thread to publish at $when, checked as a thread started
     * now would be. The same form sent twice (the same upload key) gives the
     * thread the first one scheduled.
     *
     * @param list<string> $tags tag names from TagService::parse()
     * @param Post|null $replyTo the post in another thread that the thread answers
     * @param array<int, mixed> $answers what it says to the forum's fields, from ThreadFieldValues::sent()
     */
    public function schedule(
        Visitor $visitor,
        Node $node,
        string $title,
        string $message,
        string $attachmentKey,
        ?PollInput $poll,
        int $prefixId,
        ThreadType $type,
        array $tags,
        ?Post $replyTo,
        string $when,
        array $answers = [],
    ): ScheduledThread {
        $user = $visitor->requireMember();
        if (!$this->policy->canScheduleThread($visitor, $node)) {
            throw new ForbiddenException();
        }
        if ($attachmentKey !== '') {
            $existing = $this->db->scalar('SELECT id FROM scheduled_threads WHERE user_id = ? AND attachment_key = ?', [$user->id, $attachmentKey]);
            $found = $existing !== null ? $this->find((int) $existing) : null;
            if ($found !== null) {
                return $found;
            }
        }
        [$publishAt, $title, $message, $answers] = $this->check($visitor, $node, $title, $message, $poll, $prefixId, $tags, $when, $answers, flood: true);
        if ($this->countFor($user->id) >= self::PER_MEMBER) {
            throw new ValidationException(['publish_at' => Runtime::translator()->get('scheduled.error_full', ['max' => self::PER_MEMBER])]);
        }
        $id = $this->db->insert('scheduled_threads', [
            'node_id' => $node->id,
            'user_id' => $user->id,
            'title' => $title,
            'message' => $message,
            'attachment_key' => $attachmentKey,
            'prefix_id' => $prefixId,
            'thread_type' => $node->mode->typeFor($type)->value,
            'tags' => self::tagsJson($tags),
            'poll' => ScheduledThread::pollToJson($poll),
            'field_values' => ThreadFieldValues::toJson($answers),
            'reply_to_post_id' => $replyTo->id ?? 0,
            'ip' => $visitor->ip,
            'publish_at' => $publishAt,
            'created_at' => $this->clock->timestamp(),
        ]);
        return $this->find($id) ?? throw new \LogicException('The scheduled thread vanished.');
    }

    /**
     * Changes a scheduled thread, checked with its author's rights as it
     * will be published with them. One that failed waits for its new time.
     *
     * @param list<string> $tags tag names from TagService::parse()
     * @param array<int, mixed> $answers what it says to the forum's fields, from ThreadFieldValues::sent()
     */
    public function update(
        Visitor $visitor,
        ScheduledThread $scheduled,
        string $title,
        string $message,
        ?PollInput $poll,
        int $prefixId,
        ThreadType $type,
        array $tags,
        string $when,
        array $answers = [],
    ): void {
        if (!$this->canManage($visitor, $scheduled)) {
            throw new ForbiddenException();
        }
        $node = $this->nodes->find($scheduled->nodeId);
        $author = $this->acting->visitor($scheduled->userId, $scheduled->ip);
        if ($author === null || $node === null || $node->type !== NodeType::Forum) {
            throw new ValidationException(['title' => Runtime::translator()->get($author === null ? 'scheduled.error_author' : 'scheduled.failure_forum')]);
        }
        [$publishAt, $title, $message, $answers] = $this->check($author, $node, $title, $message, $poll, $prefixId, $tags, $when, $answers, flood: false);
        $this->db->update('scheduled_threads', [
            'title' => $title,
            'message' => $message,
            'prefix_id' => $prefixId,
            'thread_type' => $node->mode->typeFor($type)->value,
            'tags' => self::tagsJson($tags),
            'poll' => ScheduledThread::pollToJson($poll),
            'field_values' => ThreadFieldValues::toJson($answers),
            'publish_at' => $publishAt,
            'failure' => '',
            'failed_at' => 0,
            'updated_at' => $this->clock->timestamp(),
        ], ['id' => $scheduled->id]);
        if ($visitor->id !== $scheduled->userId) {
            $this->log->record($visitor, 'scheduled_thread_edit', 'scheduled_thread', $scheduled->id, $title, $scheduled->userId, ['publish_at' => gmdate('Y-m-d H:i', $publishAt) . ' UTC']);
        }
    }

    /** Deletes a scheduled thread and the files uploaded for it; false when it is gone already. */
    public function delete(Visitor $visitor, ScheduledThread $scheduled): bool
    {
        if (!$this->canManage($visitor, $scheduled)) {
            throw new ForbiddenException();
        }
        if ($this->db->execute('DELETE FROM scheduled_threads WHERE id = ?', [$scheduled->id]) !== 1) {
            return false;
        }
        $this->attachments->discardPending($scheduled->attachmentKey, $scheduled->userId);
        if ($visitor->id !== $scheduled->userId) {
            $this->log->record($visitor, 'scheduled_thread_delete', 'scheduled_thread', $scheduled->id, $scheduled->title, $scheduled->userId, ['publish_at' => gmdate('Y-m-d H:i', $scheduled->publishAt) . ' UTC']);
        }
        return true;
    }

    /**
     * Publishes a scheduled thread at once, as its author; null when it was
     * published or deleted meanwhile.
     *
     * @throws ValidationException (field publish) when it cannot be published; it stays as it was
     */
    public function publishNow(Visitor $visitor, ScheduledThread $scheduled): ?Thread
    {
        if (!$this->canManage($visitor, $scheduled)) {
            throw new ForbiddenException();
        }
        [$thread, $failure, $reason] = $this->attempt($scheduled, retry: true);
        if ($failure !== null) {
            throw new ValidationException(['publish' => $reason ?? Runtime::translator()->get('scheduled.failure_' . $failure)]);
        }
        if ($thread !== null && $visitor->id !== $scheduled->userId) {
            $this->log->record($visitor, 'scheduled_thread_publish', 'thread', $thread->id, $thread->title, $scheduled->userId);
        }
        return $thread;
    }

    /**
     * Publishes a forum's threads whose time has come, for whoever opens it
     * before the background tasks run; true when one appeared.
     */
    public function catchUp(int $nodeId): bool
    {
        // Nearly always there are none: the names that go with them are looked up only for what is due.
        $due = $this->db->ints(
            'SELECT id FROM scheduled_threads WHERE node_id = ? AND publish_at <= ? AND failed_at = 0 ORDER BY publish_at, id LIMIT ' . self::CATCH_UP,
            [$nodeId, $this->clock->timestamp()],
        );
        $published = false;
        foreach ($due as $id) {
            $thread = $this->find($id);
            $published = ($thread !== null && $this->publishDue($thread)) || $published;
        }
        return $published;
    }

    /**
     * Publishes the due threads among those listed, for whoever looks at the
     * list; true when one appeared or failed.
     *
     * @param list<ScheduledThread> $scheduled
     */
    public function catchUpAmong(array $scheduled): bool
    {
        $now = $this->clock->timestamp();
        $due = array_slice(array_values(array_filter($scheduled, static fn (ScheduledThread $s): bool => !$s->hasFailed() && $s->publishAt <= $now)), 0, self::CATCH_UP);
        foreach ($due as $entry) {
            $this->publishDue($entry);
        }
        return $due !== [];
    }

    /** Publishes the threads whose time has come, oldest first; returns how many appeared. */
    public function runDue(int $limit = 100): int
    {
        $rows = $this->db->select(
            self::SELECT . ' WHERE s.publish_at <= ? AND s.failed_at = 0 ORDER BY s.publish_at, s.id LIMIT ' . max(1, $limit),
            [$this->clock->timestamp()],
        );
        $published = 0;
        foreach ($rows as $row) {
            if ($this->publishDue($this->scheduled($row))) {
                $published++;
            }
        }
        return $published;
    }

    /** A due thread: published, or kept with the reason it could not be (and its author told once). */
    private function publishDue(ScheduledThread $scheduled): bool
    {
        [$thread, $failure] = $this->attempt($scheduled, retry: false);
        if ($failure !== null) {
            $marked = $this->db->execute(
                'UPDATE scheduled_threads SET failure = ?, failed_at = ? WHERE id = ? AND failed_at = 0',
                [$failure, $this->clock->timestamp(), $scheduled->id],
            );
            if ($marked === 1) {
                $this->logger->info('A scheduled thread could not be published.', ['scheduled_thread' => $scheduled->id, 'reason' => $failure]);
                $this->alerts->send($scheduled->userId, null, AlertType::ScheduledFailed, 'scheduled_thread', $scheduled->id, ['title' => $scheduled->title]);
            }
        }
        return $thread !== null;
    }

    /**
     * Starts the thread as its author. Whoever removes the scheduled thread
     * publishes it, in the same transaction: two runs never both do, and one
     * that fails leaves it as it was.
     *
     * @param bool $retry also one that failed before (published by hand)
     * @return array{0: ?Thread, 1: ?string, 2: ?string} the thread (null when
     *         another run published or removed it first), the failure and a
     *         message that says more, if any
     */
    private function attempt(ScheduledThread $scheduled, bool $retry): array
    {
        $author = $this->acting->visitor($scheduled->userId, $scheduled->ip);
        if ($author === null) {
            return [null, 'author', null];
        }
        $node = $this->nodes->find($scheduled->nodeId);
        if ($node === null || $node->type !== NodeType::Forum) {
            return [null, 'forum', null];
        }
        $replyTo = $scheduled->replyToPostId > 0 ? $this->posts->find($scheduled->replyToPostId) : null;
        try {
            $thread = $this->db->transaction(function (Connection $db) use ($scheduled, $retry, $author, $node, $replyTo): ?Thread {
                if ($db->execute('DELETE FROM scheduled_threads WHERE id = ?' . ($retry ? '' : ' AND failed_at = 0'), [$scheduled->id]) !== 1) {
                    return null;
                }
                return $this->posting->createThread(
                    $author,
                    $node,
                    $scheduled->title,
                    $scheduled->message,
                    $scheduled->attachmentKey,
                    $scheduled->poll,
                    $scheduled->prefixId,
                    $scheduled->type,
                    $scheduled->tags,
                    $replyTo,
                    // The wait between posts was checked when they scheduled it.
                    flood: false,
                    answers: $scheduled->answers,
                );
            });
            return [$thread, null, null];
        } catch (ForbiddenException) {
            return [null, 'permission', null];
        } catch (ValidationException $e) {
            return [null, 'invalid', $e->getMessage()];
        } catch (Throwable $e) {
            $this->logger->error("A scheduled thread could not be published: {$e->getMessage()}", ['exception' => $e, 'scheduled_thread' => $scheduled->id]);
            return [null, 'error', null];
        }
    }

    /**
     * The time, title, message and answers of a thread to schedule, checked
     * together.
     *
     * @param list<string> $tags
     * @param array<int, mixed> $answers
     * @return array{int, string, string, array<int, string|list<int>>}
     */
    private function check(Visitor $author, Node $node, string $title, string $message, ?PollInput $poll, int $prefixId, array $tags, string $when, array $answers, bool $flood): array
    {
        $errors = [];
        $publishAt = 0;
        $checked = [];
        try {
            $publishAt = $this->checkTime($when);
        } catch (ValidationException $e) {
            $errors = $e->errors;
        }
        try {
            [$title, $message, $checked] = $this->posting->validateThread($author, $node, $title, $message, $poll, $prefixId, $tags, $flood, $answers);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        } catch (ForbiddenException) {
            $errors += ['title' => Runtime::translator()->get('scheduled.failure_permission')];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [$publishAt, $title, $message, $checked];
    }

    /**
     * Who sees which scheduled threads: their own, and all of the forums
     * where they may edit any post.
     *
     * @return array{0: ?string, 1: list<mixed>}
     */
    private function scope(Visitor $visitor, int $nodeId): array
    {
        if ($visitor->isGuest) {
            return [null, []];
        }
        $moderated = array_values(array_filter(
            $visitor->permissions->nodesWith(Permission::ModEditAny),
            static fn (int $id): bool => $visitor->can(Permission::ViewNode, $id),
        ));
        if ($nodeId > 0) {
            return in_array($nodeId, $moderated, true)
                ? ['s.node_id = ?', [$nodeId]]
                : ['s.node_id = ? AND s.user_id = ?', [$nodeId, $visitor->id]];
        }
        return $moderated === []
            ? ['s.user_id = ?', [$visitor->id]]
            : ['(s.user_id = ? OR s.node_id IN (?))', [$visitor->id, $moderated]];
    }

    /**
     * @param list<string> $tags
     */
    private static function tagsJson(array $tags): ?string
    {
        return $tags === [] ? null : json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function scheduled(array $row): ScheduledThread
    {
        return ScheduledThread::fromRow($this->translations->joined($row, 'forum_title', Translatable::Forum, 'node_id'));
    }
}
