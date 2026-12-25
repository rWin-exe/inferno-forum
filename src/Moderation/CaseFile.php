<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Admin\AdminLog;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Permission\Permission;
use Inferno\Report\ReportService;
use Inferno\User\User;
use Inferno\View\Runtime;
use Inferno\Warning\Warning;

/**
 * Everything staff know about one member, on one page: notes, warnings,
 * bans and other moderation, reports about the member and by the member,
 * and former names, newest first.
 *
 * Whoever may warn or ban members, or manage them, opens case files. Each
 * part needs the right that goes with it elsewhere: warnings need the right
 * to warn, the moderation log the right to read it (bans and warnings taken
 * back show to those who may ban or warn), reports the right to handle them,
 * for content they may read. The case files of staff, and one's own, are
 * for those who manage members; those of administrators, for full ones.
 */
final readonly class CaseFile
{
    public const int PER_PAGE = 30;

    /** What the timeline can be narrowed to, and what each part holds. */
    public const array SECTIONS = [
        'all' => ['joined', 'note', 'warning', 'action', 'admin', 'reported', 'reporter', 'rename'],
        'notes' => ['note'],
        'warnings' => ['warning'],
        'log' => ['action', 'admin'],
        'reports' => ['reported', 'reporter'],
        'names' => ['rename'],
    ];

    public function __construct(
        private Connection $db,
        private PrivilegeGuard $guard,
        private MemberNotes $notes,
        private ReportService $reports,
    ) {
    }

    /** Why the visitor may not open the member's case file, or null. */
    public function refusal(Visitor $visitor, User $member): ?string
    {
        $translator = Runtime::translator();
        return match (true) {
            $visitor->isGuest,
            !$visitor->can(Permission::ModWarnMembers) && !$visitor->can(Permission::ModBanMembers) && !$visitor->can(Permission::AdminMembers) => $translator->get('errors.no_permission'),
            ($member->isStaff || $member->id === $visitor->id) && !$visitor->can(Permission::AdminMembers) => $translator->get('case_file.refused_staff'),
            !$this->guard->isFullAdministrator($visitor) && $this->guard->isPrivileged($member) => $translator->get('admin.full_admin_only'),
            default => null,
        };
    }

    public function canOpen(Visitor $visitor, User $member): bool
    {
        return $this->refusal($visitor, $member) === null;
    }

    /**
     * The parts of a case file the visitor may read.
     *
     * @return list<string>
     */
    public function kinds(Visitor $visitor): array
    {
        $kinds = ['joined', 'note', 'rename'];
        if ($visitor->can(Permission::ModWarnMembers)) {
            $kinds[] = 'warning';
        }
        if ($this->logActions($visitor) !== []) {
            $kinds[] = 'action';
        }
        if ($visitor->can(Permission::AdminMembers)) {
            $kinds[] = 'admin';
        }
        if ($visitor->can(Permission::ModHandleReports)) {
            array_push($kinds, 'reported', 'reporter');
        }
        return $kinds;
    }

    /**
     * The sections the visitor may narrow the timeline to.
     *
     * @return list<string>
     */
    public function sections(Visitor $visitor): array
    {
        $kinds = $this->kinds($visitor);
        return array_keys(array_filter(self::SECTIONS, static fn (array $sectionKinds): bool => array_intersect($sectionKinds, $kinds) !== []));
    }

    /**
     * One page of the timeline, newest first.
     *
     * @return array{entries: list<CaseFileEntry>, total: int}
     */
    public function timeline(Visitor $visitor, User $member, string $section, int $page): array
    {
        $kinds = array_values(array_intersect(self::SECTIONS[$section] ?? self::SECTIONS['all'], $this->kinds($visitor)));
        [$sql, $params] = $this->union($visitor, $member, $kinds);
        if ($sql === null) {
            return ['entries' => [], 'total' => 0];
        }
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM ({$sql}) entries", $params);
        $rows = $this->db->select(
            "{$sql} ORDER BY at DESC, kind, id DESC LIMIT ? OFFSET ?",
            [...$params, self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE],
        );
        return ['entries' => $this->hydrate($member, $rows), 'total' => $total];
    }

    /**
     * The counts at the top of a case file, for the parts the visitor may read.
     *
     * @return array<string, int>
     */
    public function summary(Visitor $visitor, User $member): array
    {
        $counts = [
            'notes' => $this->notes->count($member->id),
            'names' => (int) $this->db->scalar('SELECT COUNT(*) FROM username_changes WHERE user_id = ?', [$member->id]),
        ];
        if ($visitor->can(Permission::ModWarnMembers)) {
            $counts['warnings'] = (int) $this->db->scalar('SELECT COUNT(*) FROM warnings WHERE user_id = ?', [$member->id]);
        }
        if (in_array('member_ban', $this->logActions($visitor) ?? ['member_ban'], true)) {
            $counts['bans'] = (int) $this->db->scalar("SELECT COUNT(*) FROM moderation_log WHERE content_user_id = ? AND action = 'member_ban'", [$member->id]);
        }
        if ($visitor->can(Permission::ModHandleReports)) {
            [$scope, $params] = $this->reports->scope($visitor, 'r');
            $against = $this->db->first(
                "SELECT COUNT(*) AS total, SUM(CASE WHEN r.state = 'open' THEN 1 ELSE 0 END) AS open FROM reports r WHERE r.content_user_id = ? AND {$scope}",
                [$member->id, ...$params],
            );
            $counts['reports'] = (int) ($against['total'] ?? 0);
            $counts['reports_open'] = (int) ($against['open'] ?? 0);
            $counts['reports_filed'] = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM report_comments c INNER JOIN reports r ON r.id = c.report_id WHERE c.user_id = ? AND c.is_report = 1 AND {$scope}",
                [$member->id, ...$params],
            );
        }
        return $counts;
    }

    /**
     * Which moderation log entries about the member the visitor may read:
     * null for all of them, else those that go with their rights.
     *
     * @return list<string>|null
     */
    private function logActions(Visitor $visitor): ?array
    {
        if ($visitor->can(Permission::ModViewLog)) {
            return null;
        }
        $actions = [];
        if ($visitor->can(Permission::ModBanMembers)) {
            array_push($actions, 'member_ban', 'member_unban', 'member_spam_clean');
        }
        if ($visitor->can(Permission::ModWarnMembers)) {
            array_push($actions, 'warning_delete', 'warning_withdraw', 'member_hold', 'member_hold_lift');
        }
        if ($visitor->can(Permission::ModApproveRegistrations)) {
            $actions[] = 'registration_approve';
        }
        return $actions;
    }

    /**
     * What administrators do to members that both logs have, and that the
     * visitor already reads in the moderation log.
     *
     * @return list<string>
     */
    private function inBothLogs(Visitor $visitor): array
    {
        $both = ['member_ban', 'member_unban', 'member_reset_2fa'];
        return array_values(array_intersect($both, $this->logActions($visitor) ?? $both));
    }

    /**
     * @param list<string> $kinds
     * @return array{0: string|null, 1: list<mixed>}
     */
    private function union(Visitor $visitor, User $member, array $kinds): array
    {
        $parts = [];
        $params = [];
        foreach ($kinds as $kind) {
            switch ($kind) {
                case 'joined':
                    $parts[] = "SELECT 'joined' AS kind, id, created_at AS at FROM users WHERE id = ?";
                    $params[] = $member->id;
                    break;
                case 'note':
                    $parts[] = "SELECT 'note' AS kind, id, created_at AS at FROM member_notes WHERE user_id = ?";
                    $params[] = $member->id;
                    break;
                case 'warning':
                    $parts[] = "SELECT 'warning' AS kind, id, created_at AS at FROM warnings WHERE user_id = ?";
                    $params[] = $member->id;
                    break;
                case 'action':
                    $sql = "SELECT 'action' AS kind, id, created_at AS at FROM moderation_log WHERE content_user_id = ?";
                    $params[] = $member->id;
                    $actions = $this->logActions($visitor);
                    if ($actions !== null) {
                        $sql .= ' AND action IN (?)';
                        $params[] = $actions;
                    }
                    // Warnings have their own entries, with more to say.
                    if (in_array('warning', $kinds, true)) {
                        $sql .= " AND action <> 'member_warn'";
                    }
                    $parts[] = $sql;
                    break;
                case 'admin':
                    $sql = "SELECT 'admin' AS kind, id, created_at AS at FROM admin_log WHERE target_type = 'user' AND target_id = ?";
                    $params[] = $member->id;
                    $twice = in_array('action', $kinds, true) ? $this->inBothLogs($visitor) : [];
                    if ($twice !== []) {
                        $sql .= ' AND action NOT IN (?)';
                        $params[] = $twice;
                    }
                    $parts[] = $sql;
                    break;
                case 'reported':
                    [$scope, $scopeParams] = $this->reports->scope($visitor);
                    $parts[] = "SELECT 'reported' AS kind, id, first_report_at AS at FROM reports WHERE content_user_id = ? AND {$scope}";
                    array_push($params, $member->id, ...$scopeParams);
                    break;
                case 'reporter':
                    [$scope, $scopeParams] = $this->reports->scope($visitor, 'r');
                    $parts[] = "SELECT 'reporter' AS kind, c.id, c.created_at AS at FROM report_comments c INNER JOIN reports r ON r.id = c.report_id WHERE c.user_id = ? AND c.is_report = 1 AND {$scope}";
                    array_push($params, $member->id, ...$scopeParams);
                    break;
                case 'rename':
                    $parts[] = "SELECT 'rename' AS kind, id, created_at AS at FROM username_changes WHERE user_id = ?";
                    $params[] = $member->id;
                    break;
            }
        }
        return $parts === [] ? [null, []] : [implode(' UNION ALL ', $parts), $params];
    }

    /**
     * @param list<array<string, scalar|null>> $rows kind, id, at
     * @return list<CaseFileEntry>
     */
    private function hydrate(User $member, array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row['kind']][] = (int) $row['id'];
        }
        $loaded = [
            'note' => $this->notes->findMany($ids['note'] ?? []),
            'warning' => $this->keyed('SELECT * FROM warnings WHERE id IN (?)', $ids['warning'] ?? [], static fn (array $row): Warning => Warning::fromRow($row)),
            'action' => $this->keyed('SELECT * FROM moderation_log WHERE id IN (?)', $ids['action'] ?? [], ModerationLog::present(...)),
            'admin' => $this->keyed('SELECT a.*, u.username FROM admin_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.id IN (?)', $ids['admin'] ?? [], AdminLog::present(...)),
            // With what the latest report said, for a reason to read without opening it.
            'reported' => $this->keyed(
                'SELECT r.*, (SELECT c.message FROM report_comments c WHERE c.report_id = r.id AND c.is_report = 1 ORDER BY c.id DESC LIMIT 1) AS latest_reason
                 FROM reports r WHERE r.id IN (?)',
                $ids['reported'] ?? [],
                static fn (array $row): array => $row,
            ),
            'reporter' => $this->keyed(
                'SELECT c.*, r.content_type, r.content_title, r.content_user_id, r.content_username, r.state AS report_state
                 FROM report_comments c INNER JOIN reports r ON r.id = c.report_id WHERE c.id IN (?)',
                $ids['reporter'] ?? [],
                static fn (array $row): array => $row,
            ),
            'rename' => $this->keyed('SELECT * FROM username_changes WHERE id IN (?)', $ids['rename'] ?? [], static fn (array $row): array => $row),
        ];
        $entries = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            $id = (int) $row['id'];
            $subject = $kind === 'joined' ? $member : ($loaded[$kind][$id] ?? null);
            if ($subject !== null) {
                $entries[] = new CaseFileEntry($kind, $id, (int) $row['at'], $subject);
            }
        }
        return $entries;
    }

    /**
     * @template T
     * @param list<int> $ids
     * @param callable(array<string, scalar|null>): T $map
     * @return array<int, T>
     */
    private function keyed(string $sql, array $ids, callable $map): array
    {
        $items = [];
        foreach ($ids === [] ? [] : $this->db->select($sql, [$ids]) as $row) {
            $items[(int) $row['id']] = $map($row);
        }
        return $items;
    }
}
