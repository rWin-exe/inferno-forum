<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Auth\Visitor;
use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

final readonly class AdminLog
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private GuestPageVersion $guestPages,
    ) {
    }

    /** Columns that hold a yes or no. */
    private const string FLAG = '/^(is|has|allow|require|requires|moderate|count|show|auto)_|^(active|dismissible)$/';

    /** Areas the log can be filtered by, each a set of action prefixes; every action belongs to one. */
    public const array AREAS = [
        'board' => ['settings_', 'maintenance_', 'appearance_', 'legal_', 'notice_', 'page_', 'menu_', 'block_', 'phrase_', 'translation_', 'emoji_'],
        'forums' => ['node_', 'prefix_', 'thread_field_', 'tag_', 'reaction_', 'macro_', 'saved_reply_', 'batch_threads'],
        'members' => ['member_', 'group_', 'title_ladder_', 'profile_field_', 'warning_', 'trophy_', 'promotion_', 'view_as_', 'batch_members', 'invitation_'],
        'integrations' => ['api_key_', 'webhook_', 'extension_', 'sign_in_provider_', 'website_'],
        'system' => ['tool_', 'cron_', 'mail_'],
    ];

    /**
     * @param array<string, scalar|null> $details
     * @param list<array{field: string, from: mixed, to: mixed, excerpt?: true}> $changes see Changes
     * @param string $label the name of what was changed, kept for when it is gone
     */
    public function record(Visitor $admin, string $action, string $targetType = '', int $targetId = 0, array $details = [], array $changes = [], string $label = ''): void
    {
        $this->db->insert('admin_log', [
            'user_id' => $admin->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'target_label' => mb_substr($label, 0, 191),
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'changes' => $changes === [] ? null : json_encode($changes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip' => $admin->ip,
            'created_at' => $this->clock->timestamp(),
        ]);
        // Whatever an administrator changed, guests see it at once.
        $this->guestPages->invalidate();
    }

    /**
     * A row as it is now, for Changes::between(): without its id, times,
     * rendered HTML and counters that change by themselves.
     *
     * @return array<string, scalar|null>
     */
    public function snapshot(string $table, int $id): array
    {
        if (preg_match('/^[a-z_]+$/', $table) !== 1) {
            throw new \InvalidArgumentException('Not a table name: ' . $table);
        }
        $row = $this->db->first('SELECT * FROM ' . $table . ' WHERE id = ?', [$id]) ?? [];
        $snapshot = [];
        foreach ($row as $column => $value) {
            if ($column === 'id' || $column === 'render_version' || str_starts_with($column, 'last_') || str_ends_with($column, '_at') || str_ends_with($column, '_html') || str_ends_with($column, '_count')) {
                continue;
            }
            // Flags come back as 0 and 1 from some databases and as booleans from others.
            $snapshot[$column] = preg_match(self::FLAG, $column) === 1 && $value !== null ? (bool) $value : $value;
        }
        return $snapshot;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $limit = 50, int $offset = 0): array
    {
        return $this->page($limit, $offset)['entries'];
    }

    /**
     * One page of the log, newest first, optionally of one area and one
     * administrator.
     *
     * @return array{entries: list<array<string, mixed>>, total: int}
     */
    public function page(int $limit, int $offset, ?string $area = null, ?int $userId = null): array
    {
        $where = [];
        $bindings = [];
        if ($area !== null && isset(self::AREAS[$area])) {
            $where[] = '(' . implode(' OR ', array_fill(0, count(self::AREAS[$area]), 'a.action LIKE ?')) . ')';
            foreach (self::AREAS[$area] as $prefix) {
                $bindings[] = $prefix . '%';
            }
        }
        if ($userId !== null) {
            $where[] = 'a.user_id = ?';
            $bindings[] = $userId;
        }
        $sql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $entries = $this->db->select(
            'SELECT a.*, u.username FROM admin_log a LEFT JOIN users u ON u.id = a.user_id' . $sql . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?',
            [...$bindings, $limit, $offset],
        );
        return [
            'entries' => array_map(self::present(...), $entries),
            'total' => (int) $this->db->scalar('SELECT COUNT(*) FROM admin_log a' . $sql, $bindings),
        ];
    }

    /**
     * An entry with its changes and details as lists, for showing it.
     *
     * @param array<string, scalar|null> $row admin_log columns
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $changes = json_decode((string) ($row['changes'] ?? ''), true);
        $details = json_decode((string) ($row['details'] ?? ''), true);
        $details = is_array($details) ? array_filter($details, static fn (mixed $v, int|string $k): bool => is_string($k) && (is_scalar($v) || $v === null), ARRAY_FILTER_USE_BOTH) : [];
        return [
            'changes' => is_array($changes) ? array_values(array_filter($changes, static fn (mixed $c): bool => is_array($c) && is_string($c['field'] ?? null))) : [],
            'details' => $details,
        ] + $row;
    }
}
