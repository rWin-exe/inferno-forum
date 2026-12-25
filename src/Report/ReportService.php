<?php

declare(strict_types=1);

namespace Inferno\Report;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Conversation\Conversation;
use Inferno\Conversation\ConversationService;
use Inferno\Conversation\Message;
use Inferno\Database\Connection;
use Inferno\Forum\Post;
use Inferno\Forum\Thread;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ModerationLog;
use Inferno\Moderation\StaffAlerts;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionHolders;
use Inferno\Profile\ProfileFieldService;
use Inferno\Profile\ProfilePost;
use Inferno\Support\Str;
use Inferno\User\AvatarService;
use Inferno\User\User;
use Inferno\User\UserSummary;
use Inferno\View\Runtime;

/**
 * Member reports of problematic content. Multiple reports of the same
 * content are merged into one case with a comment thread. A report can be
 * handed to one moderator, who then sees it among their own.
 *
 * Staff see the reports about content they may read: reports from a forum
 * they cannot open stay with those who can. Reported private messages have
 * no forum; everyone who handles reports sees them.
 */
final readonly class ReportService
{
    /** The lists of reports: all open ones, those handed to the visitor, those handed to nobody, and closed ones. */
    public const array FILTERS = ['open', 'mine', 'unassigned', 'resolved', 'rejected'];

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private PermissionHolders $holders,
        private AlertService $alerts,
        private StaffAlerts $staffAlerts,
        private AvatarService $avatars,
        private ProfileFieldService $fields,
        private ModerationLog $log,
    ) {
    }

    /** The report keeps the post as it was: its author may edit or delete it before a moderator looks. */
    public function reportPost(Visitor $reporter, Post $post, Thread $thread, string $reason): int
    {
        return $this->file($reporter, 'post', $post->id, $post->userId, $post->username, $thread->title, $thread->nodeId, $reason, snapshot: ['message' => $post->message]);
    }

    /**
     * Staff can only ever see the reported message itself, never the rest
     * of the private conversation.
     */
    public function reportConversationMessage(Visitor $reporter, Message $message, Conversation $conversation, string $reason): int
    {
        return $this->file($reporter, ConversationService::CONTENT_TYPE, $message->id, $message->userId, $message->username, $conversation->title, 0, $reason, snapshot: ['message' => $message->message]);
    }

    /** A profile post belongs to no forum: everyone who handles reports sees it. Its title is the profile's member. */
    public function reportProfilePost(Visitor $reporter, ProfilePost $post, string $profileName, string $reason): int
    {
        return $this->file($reporter, 'profile_post', $post->id, $post->userId, $post->username, $profileName, 0, $reason, snapshot: ['message' => $post->message]);
    }

    /**
     * What a member can be reported for: the name, the avatar, signature and
     * profile they have, and anything else.
     *
     * @return list<string>
     */
    public function memberSubjects(Visitor $reporter, User $member): array
    {
        $profile = $member->about !== '' || $member->customTitle !== '' || $member->location !== '' || $member->website !== ''
            || $this->fields->visibleValues($reporter, $member->id) !== [];
        return array_keys(array_filter([
            'name' => true,
            'avatar' => $member->avatarVersion > 0,
            'signature' => $member->signature !== '',
            'profile' => $profile,
            'other' => true,
        ]));
    }

    /**
     * A member themselves, for what they show everyone: the report keeps what
     * was reported as it was, as the member may change it before a moderator
     * looks. Everyone who handles reports sees it.
     */
    public function reportMember(Visitor $reporter, User $member, string $subject, string $reason): int
    {
        if (!in_array($subject, $this->memberSubjects($reporter, $member), true)) {
            throw new ValidationException(['subject' => Runtime::translator()->get('validation.invalid')]);
        }
        $snapshot = match ($subject) {
            'name' => ['username' => $member->username],
            // Avatar files are replaced in place, so only a fingerprint can tell later whether it changed.
            'avatar' => array_filter(['avatar' => $this->avatars->fingerprint($member)], static fn (?string $value): bool => $value !== null && $value !== ''),
            'signature' => ['signature' => $member->signature],
            // With the custom profile fields the reporter could see, as field_<id>.
            'profile' => array_filter([
                'custom_title' => $member->customTitle,
                'location' => $member->location,
                'website' => $member->website,
                'about' => $member->about,
                ...array_column(array_map(static fn (array $entry): array => ['field_' . $entry['field']->id, $entry['value']], $this->fields->visibleValues($reporter, $member->id)), 1, 0),
            ], static fn (string $value): bool => $value !== ''),
            default => [],
        };
        return $this->file($reporter, 'user', $member->id, $member->id, $member->username, $member->username, 0, $reason, $subject, $snapshot);
    }

    /**
     * @param array<string, scalar> $snapshot
     */
    private function file(Visitor $reporter, string $type, int $contentId, int $contentUserId, string $contentUsername, string $title, int $nodeId, string $reason, string $subject = '', array $snapshot = []): int
    {
        $user = $reporter->requireMember();
        $reason = mb_substr(Str::clean($reason), 0, 2000);
        $now = $this->clock->timestamp();
        $title = mb_substr($title, 0, 150);

        /** @var array{0: int, 1: bool} $filed */
        $filed = $this->db->transaction(function (Connection $db) use ($user, $type, $contentId, $contentUserId, $contentUsername, $title, $nodeId, $reason, $now, $subject, $snapshot): array {
            $report = $db->first('SELECT id, state, resolved_at FROM reports WHERE content_type = ? AND content_id = ?', [$type, $contentId]);
            // One report per member and subject while a case is open: reporting the same again
            // would only raise the count (a member's name and their signature are different matters).
            if ($report !== null && $report['state'] === 'open' && $db->scalar(
                'SELECT 1 FROM report_comments WHERE report_id = ? AND user_id = ? AND is_report = ? AND subject = ? AND created_at >= ?',
                [(int) $report['id'], $user->id, true, $subject, (int) $report['resolved_at']],
            ) !== null) {
                throw new ValidationException(['reason' => Runtime::translator()->get('moderation.already_reported')]);
            }
            if ($report === null) {
                $reportId = $db->insert('reports', [
                    'content_type' => $type,
                    'content_id' => $contentId,
                    'content_user_id' => $contentUserId,
                    'content_username' => $contentUsername,
                    'content_title' => $title,
                    'node_id' => $nodeId,
                    'state' => 'open',
                    'report_count' => 1,
                    'first_report_at' => $now,
                    'last_report_at' => $now,
                ]);
                $opened = true;
            } else {
                $reportId = (int) $report['id'];
                $opened = $report['state'] !== 'open';
                $db->execute("UPDATE reports SET report_count = report_count + 1, last_report_at = ?, state = 'open' WHERE id = ?", [$now, $reportId]);
            }
            $db->insert('report_comments', [
                'report_id' => $reportId,
                'user_id' => $user->id,
                'username' => $user->username,
                'message' => $reason,
                'is_report' => true,
                'subject' => $subject,
                'snapshot' => $snapshot === [] ? null : json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
            ]);
            return [$reportId, $opened];
        });
        [$reportId, $opened] = $filed;
        // Staff hear of a case once: when it opens, or opens again after it was closed.
        if ($opened) {
            $this->staffAlerts->reportOpened($reportId, $title, $nodeId, $user->id, $user->username);
        }
        return $reportId;
    }

    /**
     * Whether the visitor may see this report: they handle reports and may read where the content is.
     *
     * @param array<string, scalar|null> $report
     */
    public function canSee(Visitor $visitor, array $report): bool
    {
        $nodeId = (int) $report['node_id'];
        return $visitor->can(Permission::ModHandleReports)
            && ($nodeId === 0 || ($visitor->can(Permission::ViewNode, $nodeId) && $visitor->can(Permission::ViewThreads, $nodeId)));
    }

    /**
     * The reports the visitor may see, as SQL for a WHERE clause on reports (aliased $alias).
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function scope(Visitor $visitor, string $alias = 'reports'): array
    {
        $nodes = array_values(array_intersect(
            $visitor->permissions->nodesWith(Permission::ViewNode),
            $visitor->permissions->nodesWith(Permission::ViewThreads),
        ));
        return $nodes === []
            ? ["{$alias}.node_id = 0", []]
            : ["({$alias}.node_id = 0 OR {$alias}.node_id IN (?))", [$nodes]];
    }

    public function openCount(Visitor $visitor): int
    {
        return $this->count($visitor, 'open');
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function list(Visitor $visitor, string $filter = 'open', int $limit = 50, int $offset = 0): array
    {
        if (!$visitor->can(Permission::ModHandleReports)) {
            return [];
        }
        [$where, $params] = $this->filterSql($visitor, $filter);
        $order = in_array($filter, ['resolved', 'rejected'], true) ? 'resolved_at DESC, id DESC' : 'last_report_at DESC, id DESC';
        return $this->db->select("SELECT * FROM reports WHERE {$where} ORDER BY {$order} LIMIT ? OFFSET ?", [...$params, $limit, $offset]);
    }

    public function count(Visitor $visitor, string $filter = 'open'): int
    {
        if (!$visitor->can(Permission::ModHandleReports)) {
            return 0;
        }
        [$where, $params] = $this->filterSql($visitor, $filter);
        return (int) $this->db->scalar("SELECT COUNT(*) FROM reports WHERE {$where}", $params);
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT * FROM reports WHERE id = ?', [$id]);
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function comments(int $reportId): array
    {
        return $this->db->select('SELECT * FROM report_comments WHERE report_id = ? ORDER BY created_at, id', [$reportId]);
    }

    public function resolve(Visitor $moderator, int $reportId, string $state, string $comment): void
    {
        if (!in_array($state, ['open', 'resolved', 'rejected'], true)) {
            return;
        }
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($moderator, $reportId, $state, $comment, $now): void {
            $db->update('reports', [
                'state' => $state,
                'resolved_by_user_id' => $state === 'open' ? 0 : $moderator->id,
                'resolved_at' => $state === 'open' ? 0 : $now,
            ], ['id' => $reportId]);
            $db->insert('report_comments', [
                'report_id' => $reportId,
                'user_id' => $moderator->id,
                'username' => $moderator->username,
                'message' => mb_substr(Str::clean($comment), 0, 2000),
                'is_report' => false,
                'state_change' => $state,
                'created_at' => $now,
            ]);
            // Decisions belong in the moderation log, and on the reported member's case file.
            $report = $db->first('SELECT content_type, content_id, content_title, content_user_id FROM reports WHERE id = ?', [$reportId]);
            if ($report !== null) {
                $this->log->record($moderator, 'report_' . $state, (string) $report['content_type'], (int) $report['content_id'], (string) $report['content_title'], (int) $report['content_user_id'], ['report' => $reportId]);
            }
        });
    }

    /**
     * The staff a report can be handed to: those who handle reports and may
     * read where the content is.
     *
     * @param array<string, scalar|null> $report
     * @return list<UserSummary>
     */
    public function handlers(array $report): array
    {
        $nodeId = (int) $report['node_id'];
        return $nodeId === 0
            ? $this->holders->summaries(Permission::ModHandleReports)
            : $this->holders->summaries([Permission::ModHandleReports, Permission::ViewNode, Permission::ViewThreads], $nodeId);
    }

    /**
     * Hands the report to a moderator, or to nobody with 0. Someone else who
     * is handed a report gets an alert.
     *
     * @param array<string, scalar|null> $report
     * @return bool whether anything changed
     * @throws ValidationException when the member may not handle this report
     */
    public function assign(Visitor $by, array $report, int $assigneeId): bool
    {
        $moderator = $by->requireMember();
        $reportId = (int) $report['id'];
        if ($assigneeId === (int) $report['assigned_user_id']) {
            return false;
        }
        $assignee = null;
        if ($assigneeId !== 0) {
            $assignee = array_find($this->handlers($report), static fn (UserSummary $handler): bool => $handler->id === $assigneeId);
            if ($assignee === null) {
                throw new ValidationException(['assignee' => Runtime::translator()->get('moderation.assignee_invalid')]);
            }
        }
        $now = $this->clock->timestamp();
        $changed = $this->db->transaction(function (Connection $db) use ($moderator, $report, $reportId, $assignee, $now): bool {
            // Two moderators taking the same report at once: the first one keeps it.
            if ($db->execute(
                'UPDATE reports SET assigned_user_id = ?, assigned_at = ? WHERE id = ? AND assigned_user_id = ?',
                [$assignee->id ?? 0, $assignee === null ? 0 : $now, $reportId, (int) $report['assigned_user_id']],
            ) === 0) {
                return false;
            }
            $db->insert('report_comments', [
                'report_id' => $reportId,
                'user_id' => $moderator->id,
                'username' => $moderator->username,
                'message' => '',
                'is_report' => false,
                'state_change' => $assignee === null ? 'unassigned' : 'assigned',
                'assigned_user_id' => $assignee->id ?? 0,
                'assigned_username' => $assignee->username ?? '',
                'created_at' => $now,
            ]);
            return true;
        });
        if ($changed && $assignee !== null && $assignee->id !== $moderator->id) {
            $this->alerts->send($assignee->id, $moderator->summary(), AlertType::ReportAssigned, 'report', $reportId, ['title' => (string) $report['content_title']]);
        }
        return $changed;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function filterSql(Visitor $visitor, string $filter): array
    {
        [$scope, $params] = $this->scope($visitor);
        return match ($filter) {
            'mine' => ["state = 'open' AND assigned_user_id = ? AND {$scope}", [$visitor->id, ...$params]],
            'unassigned' => ["state = 'open' AND assigned_user_id = 0 AND {$scope}", $params],
            'resolved', 'rejected' => ["state = ? AND {$scope}", [$filter, ...$params]],
            default => ["state = 'open' AND {$scope}", $params],
        };
    }
}
