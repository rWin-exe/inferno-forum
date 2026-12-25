<?php

declare(strict_types=1);

namespace Inferno\Admin\Batch;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\ActingMember;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\Tag;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadType;
use Inferno\Forum\ThreadTypes;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\HttpException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\BanService;
use Inferno\Moderation\ModerationService;
use Inferno\Permission\Permission;
use Inferno\Privacy\AccountEraser;
use Inferno\Queue\Handlers\RunBatch;
use Inferno\Queue\JobQueue;
use Inferno\User\User;
use Inferno\User\UserRepository;

/**
 * Batch changes: threads or members found by criteria, changed in the
 * background in chunks, with the rights of whoever started it as they are
 * when each chunk runs. Every thread changes through the same service as by
 * hand, so the moderation log has an entry for each; the admin log notes the
 * batch itself. Staff accounts and the starter's own are never among the
 * members.
 */
final readonly class BatchJobs
{
    public const string THREADS = 'threads';
    public const string MEMBERS = 'members';
    public const int CHUNK = 50;
    public const int SAMPLES = 10;
    /** Why a batch stopped: its starter lost the right, or something went wrong (the log has the details). */
    public const string LOST_RIGHTS = 'lost_rights';
    public const string ERROR = 'error';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private JobQueue $queue,
        private ActingMember $acting,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private UserRepository $users,
        private ModerationService $moderation,
        private TagService $tags,
        private ThreadTypes $types,
        private SuggestionService $suggestions,
        private BanService $bans,
        private AccountEraser $eraser,
        private PrivilegeGuard $guard,
        private AdminLog $log,
    ) {
    }

    /** The right a kind of batch needs. */
    public static function right(string $kind): Permission
    {
        return $kind === self::THREADS ? Permission::AdminNodes : Permission::AdminMembers;
    }

    public function countThreads(ThreadCriteria $criteria): int
    {
        [$where, $params] = $criteria->where();
        return (int) $this->db->scalar("SELECT COUNT(*) FROM threads t WHERE {$where}", $params);
    }

    /**
     * @return list<Thread>
     */
    public function sampleThreads(ThreadCriteria $criteria): array
    {
        [$where, $params] = $criteria->where();
        return $this->threads->findMany($this->db->ints("SELECT t.id FROM threads t WHERE {$where} ORDER BY t.id LIMIT " . self::SAMPLES, $params));
    }

    public function countMembers(int $starterId, MemberCriteria $criteria): int
    {
        [$where, $params] = $this->memberWhere($starterId, $criteria);
        return (int) $this->db->scalar("SELECT COUNT(*) FROM users u WHERE {$where}", $params);
    }

    /**
     * @return list<User>
     */
    public function sampleMembers(int $starterId, MemberCriteria $criteria): array
    {
        [$where, $params] = $this->memberWhere($starterId, $criteria);
        return array_values(array_filter(array_map(
            fn (int $id): ?User => $this->users->find($id),
            $this->db->ints("SELECT u.id FROM users u WHERE {$where} ORDER BY u.id LIMIT " . self::SAMPLES, $params),
        )));
    }

    /** Starts a batch change; it runs after the response and, for what is left, with cron. */
    public function start(Visitor $visitor, string $kind, ThreadCriteria|MemberCriteria $criteria, BatchAction $action): int
    {
        $total = $criteria instanceof ThreadCriteria ? $this->countThreads($criteria) : $this->countMembers($visitor->id, $criteria);
        $id = $this->db->insert('batch_jobs', [
            'kind' => $kind,
            'user_id' => $visitor->id,
            'username' => $visitor->username,
            'ip' => $visitor->ip,
            'criteria' => json_encode($criteria->toArray(), JSON_THROW_ON_ERROR),
            'action' => json_encode($action->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'state' => 'queued',
            'total' => $total,
            'created_at' => $this->clock->timestamp(),
        ]);
        $this->log->record($visitor, 'batch_' . $kind, 'batch', $id, ['action' => $action->type, 'count' => $total]);
        RunBatch::queue($this->queue, $id);
        return $id;
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM batch_jobs WHERE id = ?', [$id]);
    }

    /**
     * @return list<array<string, scalar|null>> newest first
     */
    public function recent(string $kind, int $limit = 10): array
    {
        return $this->db->select('SELECT * FROM batch_jobs WHERE kind = ? ORDER BY id DESC LIMIT ' . $limit, [$kind]);
    }

    /**
     * Works through the next chunk of a batch change.
     *
     * @return bool whether more is left to do
     */
    public function process(int $id): bool
    {
        $job = $this->find($id);
        if ($job === null || in_array($job['state'], ['done', 'failed'], true)) {
            return false;
        }
        $kind = (string) $job['kind'];
        $visitor = $this->acting->visitor((int) $job['user_id'], (string) $job['ip']);
        if ($visitor === null || !$visitor->can(self::right($kind))) {
            $this->db->update('batch_jobs', ['state' => 'failed', 'error' => self::LOST_RIGHTS, 'finished_at' => $this->clock->timestamp()], ['id' => $id]);
            return false;
        }
        $action = BatchAction::fromArray(self::decode((string) $job['action']));
        $criteria = self::decode((string) $job['criteria']);
        [$where, $params] = $kind === self::THREADS
            ? ThreadCriteria::fromArray($criteria)->where()
            : $this->memberWhere($visitor->id, MemberCriteria::fromArray($criteria));
        $table = $kind === self::THREADS ? 'threads t' : 'users u';
        $alias = $kind === self::THREADS ? 't' : 'u';
        $ids = $this->db->ints(
            "SELECT {$alias}.id FROM {$table} WHERE {$where} AND {$alias}.id > ? ORDER BY {$alias}.id LIMIT " . self::CHUNK,
            [...$params, (int) $job['last_id']],
        );
        $changed = $skipped = 0;
        $lastId = (int) $job['last_id'];
        try {
            foreach ($ids as $itemId) {
                try {
                    $done = $kind === self::THREADS ? $this->changeThread($visitor, $action, $itemId) : $this->changeMember($visitor, $action, $itemId);
                } catch (HttpException) {
                    // Not allowed or not possible for this one (the same as by hand): left as it was.
                    $done = false;
                }
                $done ? $changed++ : $skipped++;
                $lastId = $itemId;
            }
        } catch (\Throwable $e) {
            // Anything else stops the batch where it is, so that it does not wait as "running" for ever.
            $this->progress($id, $changed, $skipped, $lastId, 'failed', self::ERROR);
            throw $e;
        }
        $more = count($ids) === self::CHUNK;
        $this->progress($id, $changed, $skipped, $lastId, $more ? 'running' : 'done');
        return $more;
    }

    private function progress(int $id, int $changed, int $skipped, int $lastId, string $state, ?string $error = null): void
    {
        $this->db->execute(
            'UPDATE batch_jobs SET state = ?, processed = processed + ?, changed = changed + ?, skipped = skipped + ?, last_id = ?, error = ?, finished_at = ? WHERE id = ?',
            [$state, $changed + $skipped, $changed, $skipped, $lastId, $error, $state === 'running' ? 0 : $this->clock->timestamp(), $id],
        );
    }

    /** One thread, as a moderator would change it by hand; false when there was nothing to do. */
    private function changeThread(Visitor $visitor, BatchAction $action, int $id): bool
    {
        $thread = $this->threads->find($id);
        if ($thread === null) {
            return false;
        }
        switch ($action->type) {
            case 'move':
                $target = $this->nodes->find($action->targetId);
                if ($target === null || $target->type !== NodeType::Forum || $target->id === $thread->nodeId) {
                    return false;
                }
                $this->moderation->move($visitor, $thread, $target);
                return true;
            case 'lock':
            case 'unlock':
                if ($thread->isLocked === ($action->type === 'lock')) {
                    return false;
                }
                $this->moderation->setLocked($visitor, $thread, $action->type === 'lock');
                return true;
            case 'stick':
            case 'unstick':
                if ($thread->isSticky === ($action->type === 'stick')) {
                    return false;
                }
                $this->moderation->setSticky($visitor, $thread, $action->type === 'stick');
                return true;
            case 'sink':
            case 'unsink':
                if ($thread->isSunk === ($action->type === 'sink')) {
                    return false;
                }
                $this->moderation->setSunk($visitor, $thread, $action->type === 'sink');
                return true;
            case 'prefix':
                if ($thread->prefixId === $action->targetId) {
                    return false;
                }
                $this->moderation->rename($visitor, $thread, $thread->title, $action->targetId);
                return true;
            case 'tag':
                $current = array_map(static fn (Tag $tag): string => $tag->name, $this->tags->forThread($thread->id));
                $names = $this->tags->parse(implode(',', [...$current, $action->text]));
                if (count($names) === count($current)) {
                    return false;
                }
                $this->tags->setThreadTags($visitor, $thread, $names);
                return true;
            case 'type':
                $type = ThreadType::tryFrom($action->text);
                if ($type === null || $type === $thread->type) {
                    return false;
                }
                $this->types->change($visitor, $thread, $type);
                return true;
            case 'status':
                $status = SuggestionStatus::tryFrom($action->text);
                if ($status === null || !$thread->isSuggestion() || $status === $thread->suggestionStatus) {
                    return false;
                }
                // Made for tidying up, after an import for example: hundreds of alerts at once would help nobody.
                $this->suggestions->setStatus($visitor, $thread, $status, announce: false);
                return true;
            case 'approve':
                if ($thread->state !== ContentState::Moderated) {
                    return false;
                }
                $this->moderation->approveThread($visitor, $thread);
                return true;
            case 'restore':
                if ($thread->state !== ContentState::Deleted) {
                    return false;
                }
                $this->moderation->restoreThread($visitor, $thread);
                return true;
            case 'delete':
                if ($thread->state === ContentState::Deleted) {
                    return false;
                }
                $this->moderation->deleteThread($visitor, $thread, false, $action->text);
                return true;
            case 'delete_hard':
                $this->moderation->deleteThread($visitor, $thread, true, $action->text);
                return true;
            default:
                throw new ForbiddenException();
        }
    }

    /** One member, as an administrator would change them by hand; false when there was nothing to do. */
    private function changeMember(Visitor $visitor, BatchAction $action, int $id): bool
    {
        $member = $this->users->find($id);
        // Checked again at the time: someone may have joined the team since the batch started.
        if ($member === null || $member->id === $visitor->id || $this->guard->isPrivileged($member)) {
            return false;
        }
        $this->guard->assertCanManage($visitor, $member);
        // Nor does a batch hand out a group of the team, even if it became one after the batch started.
        if (in_array($action->type, ['add_group', 'primary_group'], true) && $this->guard->isPrivilegedGroup($action->targetId)) {
            return false;
        }
        $secondary = array_values(array_diff($member->groupIds, [$member->primaryGroupId]));
        switch ($action->type) {
            case 'add_group':
                if (in_array($action->targetId, $member->groupIds, true)) {
                    return false;
                }
                $this->guard->assertCanAssignGroups($visitor, [$action->targetId]);
                return $this->setGroups($visitor, $member, $member->primaryGroupId, [...$secondary, $action->targetId]);
            case 'remove_group':
                if ($action->targetId === $member->primaryGroupId || !in_array($action->targetId, $secondary, true)) {
                    return false;
                }
                return $this->setGroups($visitor, $member, $member->primaryGroupId, array_values(array_diff($secondary, [$action->targetId])));
            case 'primary_group':
                if ($action->targetId === $member->primaryGroupId) {
                    return false;
                }
                $this->guard->assertCanAssignGroups($visitor, [$action->targetId]);
                return $this->setGroups($visitor, $member, $action->targetId, array_values(array_diff($secondary, [$action->targetId])));
            case 'ban':
                if ($member->isBanned) {
                    return false;
                }
                $this->bans->ban($visitor, $member, max(1, $action->days), $action->text);
                return true;
            case 'delete':
                $this->eraser->erase($member, $action->removeContent);
                $this->log->record($visitor, 'member_delete', 'user', $member->id);
                return true;
            default:
                throw new ForbiddenException();
        }
    }

    /**
     * @param list<int> $secondary
     */
    private function setGroups(Visitor $visitor, User $member, int $primary, array $secondary): bool
    {
        $titles = fn (array $ids): array => \Inferno\Support\Value::strings($this->db->column('SELECT title FROM user_groups WHERE id IN (?) ORDER BY title', [$ids]));
        $before = $titles($member->groupIds);
        $this->users->setGroups($member->id, $primary, $secondary);
        $this->log->record($visitor, 'member_update', 'user', $member->id, changes: Changes::between(['groups' => $before], ['groups' => $titles([$primary, ...$secondary])]), label: $member->username);
        return true;
    }

    /**
     * The members a batch may change: as the criteria say, but never staff
     * or the one who started it.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function memberWhere(int $starterId, MemberCriteria $criteria): array
    {
        [$where, $params] = $criteria->where();
        $staff = $this->guard->privilegedGroupIds();
        return [
            "{$where} AND u.id <> ? AND u.primary_group_id NOT IN (?) AND u.id NOT IN (SELECT user_id FROM user_group_members WHERE group_id IN (?))",
            [...$params, $starterId, $staff, $staff],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);
        return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
