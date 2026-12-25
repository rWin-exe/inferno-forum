<?php

declare(strict_types=1);

namespace Inferno\Alert;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Push\PushService;
use Inferno\Support\Value;
use Inferno\User\IgnoreService;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;

/**
 * In-app notifications ("alerts"). The unread counter on the member row is
 * kept in sync so the header badge costs no query.
 */
final class AlertService
{
    /** Members a grouped alert remembers, so that one who acts again is not counted twice. */
    private const int GROUP_MEMORY = 50;

    /** @var array<int, list<string>> */
    private array $preferences = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly UserRepository $users,
        private readonly IgnoreService $ignores,
        private readonly PushService $push,
    ) {
    }

    /**
     * @param array<string, scalar> $data
     */
    public function send(int $userId, ?UserSummary $actor, AlertType $type, string $contentType, int $contentId, array $data = []): void
    {
        if ($type === AlertType::Mention) {
            // Counted for trophies, also for those who want no alerts of it.
            $this->db->execute('UPDATE users SET mention_count = mention_count + 1 WHERE id = ?', [$userId]);
        }
        if ($this->wanted($userId, $actor, $type)) {
            $this->insert($userId, $actor, $type, $contentType, $contentId, $data);
        }
    }

    /**
     * Sends an alert, or adds the actor to the member's unseen alert of the
     * same kind about the same content. That alert then names the latest
     * actor, counts the others ("others" in its data) and moves to the top;
     * it stays one unread alert and sends no further push. Data named in
     * $keep keeps its first value, such as the post where reading resumes.
     *
     * @param array<string, scalar> $data
     * @param list<string> $keep
     * @return bool whether the actor joined an unseen alert, so that nothing new reached the member
     */
    public function sendGrouped(int $userId, UserSummary $actor, AlertType $type, string $contentType, int $contentId, array $data = [], array $keep = []): bool
    {
        if (!$this->wanted($userId, $actor, $type)) {
            return false;
        }
        $joined = $this->db->transaction(function (Connection $db) use ($userId, $actor, $type, $contentType, $contentId, $data, $keep): bool {
            $row = $db->first(
                'SELECT id, data FROM alerts WHERE user_id = ? AND alert_type = ? AND content_type = ? AND content_id = ? AND viewed_at = 0 ORDER BY id DESC LIMIT 1',
                [$userId, $type->value, $contentType, $contentId],
            );
            if ($row === null) {
                return false;
            }
            $old = self::decode($row['data'] ?? null);
            $actors = array_values(array_filter(array_map(intval(...), explode(',', (string) ($old['actors'] ?? ''))), static fn (int $id): bool => $id > 0));
            $others = (int) ($old['others'] ?? 0);
            if ($actors !== [] && !in_array($actor->id, $actors, true)) {
                $others++;
            }
            $actors = array_slice([$actor->id, ...array_values(array_diff($actors, [$actor->id]))], 0, self::GROUP_MEMORY);
            $db->update('alerts', [
                'actor_id' => $actor->id,
                'actor_name' => $actor->username,
                'data' => self::encode([...$data, ...array_intersect_key($old, array_flip($keep)), 'actors' => implode(',', $actors), 'others' => $others]),
                'created_at' => $this->clock->timestamp(),
            ], ['id' => (int) $row['id']]);
            return true;
        });
        if (!$joined) {
            $this->insert($userId, $actor, $type, $contentType, $contentId, [...$data, 'actors' => (string) $actor->id, 'others' => 0]);
        }
        return $joined;
    }

    /** Whether the member takes this alert from this actor at all; what moderators decided always reaches them. */
    private function wanted(int $userId, ?UserSummary $actor, AlertType $type): bool
    {
        if ($userId <= 0 || $actor?->id === $userId) {
            return false;
        }
        return !$type->isOptional()
            || (!($actor !== null && $this->ignores->isIgnoring($userId, $actor->id)) && !in_array($type->value, $this->turnedOff($userId), true));
    }

    /**
     * @param array<string, scalar> $data
     */
    private function insert(int $userId, ?UserSummary $actor, AlertType $type, string $contentType, int $contentId, array $data): void
    {
        $this->db->transaction(function (Connection $db) use ($userId, $actor, $type, $contentType, $contentId, $data): void {
            $alertId = $db->insert('alerts', [
                'user_id' => $userId,
                'actor_id' => $actor->id ?? 0,
                'actor_name' => $actor->username ?? '',
                'alert_type' => $type->value,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'data' => $data === [] ? null : self::encode($data),
                'created_at' => $this->clock->timestamp(),
            ]);
            $db->execute('UPDATE users SET alerts_unread = alerts_unread + 1 WHERE id = ?', [$userId]);
            $this->push->alertCreated($userId, $alertId);
        });
    }

    /**
     * The alert types a member turned off (remembered for the request, as
     * one post can alert many members, and one member several times).
     *
     * @return list<string>
     */
    private function turnedOff(int $userId): array
    {
        return $this->preferences[$userId] ??= array_values(array_filter(explode(',', (string) $this->db->scalar('SELECT alerts_off FROM users WHERE id = ?', [$userId]))));
    }

    /** The member's unseen alert of this kind about this content, if there is one. */
    public function unviewed(int $userId, AlertType $type, string $contentType, int $contentId): ?Alert
    {
        return $this->hydrate($this->db->select(
            'SELECT * FROM alerts WHERE user_id = ? AND alert_type = ? AND content_type = ? AND content_id = ? AND viewed_at = 0 ORDER BY id DESC LIMIT 1',
            [$userId, $type->value, $contentType, $contentId],
        ))[0] ?? null;
    }

    /**
     * Rewrites an alert to name another actor or to say something else; with
     * $touch it moves to the top as if it had just been sent.
     *
     * @param array<string, scalar> $data
     */
    public function rewrite(Alert $alert, int $actorId, string $actorName, array $data, bool $touch): void
    {
        $this->db->update('alerts', [
            'actor_id' => $actorId,
            'actor_name' => $actorName,
            'data' => $data === [] ? null : self::encode($data),
            ...($touch ? ['created_at' => $this->clock->timestamp()] : []),
        ], ['id' => $alert->id]);
    }

    /** Removes one alert, fixing the member's unread count. */
    public function remove(Alert $alert): void
    {
        $this->db->transaction(function (Connection $db) use ($alert): void {
            // Whether it still counts as unread is decided by the row, which the member may have seen meanwhile.
            if ($db->delete('alerts', ['id' => $alert->id, 'viewed_at' => 0]) > 0) {
                $db->execute('UPDATE users SET alerts_unread = CASE WHEN alerts_unread > 0 THEN alerts_unread - 1 ELSE 0 END WHERE id = ?', [$alert->userId]);
            } else {
                $db->delete('alerts', ['id' => $alert->id]);
            }
        });
    }

    /**
     * Withdraws the alerts that name only this actor and that the member has
     * already seen, such as one about a reaction that was changed or taken
     * back. Alerts about several members stay as they were seen.
     */
    public function retractSeen(AlertType $type, string $contentType, int $contentId, int $actorId): void
    {
        $rows = $this->db->select(
            'SELECT id, data FROM alerts WHERE alert_type = ? AND content_type = ? AND content_id = ? AND actor_id = ? AND viewed_at > 0',
            [$type->value, $contentType, $contentId, $actorId],
        );
        $ids = [];
        foreach ($rows as $row) {
            if ((int) (self::decode($row['data'] ?? null)['others'] ?? 0) === 0) {
                $ids[] = (int) $row['id'];
            }
        }
        if ($ids !== []) {
            $this->db->execute('DELETE FROM alerts WHERE id IN (?)', [$ids]);
        }
    }

    /** Withdraws alerts (e.g. a removed reaction), fixing unread counters: all, or only one actor's or one member's. */
    public function retract(AlertType $type, string $contentType, int $contentId, ?int $actorId = null, ?int $userId = null): void
    {
        $params = [$type->value, $contentType, $contentId];
        $only = '';
        if ($actorId !== null) {
            $only .= ' AND actor_id = ?';
            $params[] = $actorId;
        }
        if ($userId !== null) {
            $only .= ' AND user_id = ?';
            $params[] = $userId;
        }
        $this->db->transaction(function (Connection $db) use ($params, $only): void {
            $unviewed = $db->select("SELECT user_id, COUNT(*) AS n FROM alerts WHERE alert_type = ? AND content_type = ? AND content_id = ?{$only} AND viewed_at = 0 GROUP BY user_id", $params);
            foreach ($unviewed as $row) {
                $db->execute('UPDATE users SET alerts_unread = CASE WHEN alerts_unread > ? THEN alerts_unread - ? ELSE 0 END WHERE id = ?', [(int) $row['n'], (int) $row['n'], (int) $row['user_id']]);
            }
            $db->execute("DELETE FROM alerts WHERE alert_type = ? AND content_type = ? AND content_id = ?{$only}", $params);
        });
    }

    /**
     * @return list<Alert>
     */
    public function recent(int $userId, int $limit = 20, int $offset = 0): array
    {
        return $this->hydrate($this->db->select('SELECT * FROM alerts WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?', [$userId, $limit, $offset]));
    }

    public function find(int $userId, int $id): ?Alert
    {
        return $this->hydrate($this->db->select('SELECT * FROM alerts WHERE id = ? AND user_id = ?', [$id, $userId]))[0] ?? null;
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @return list<Alert>
     */
    private function hydrate(array $rows): array
    {
        $actors = $this->users->summaries(array_map(static fn (array $r): int => (int) $r['actor_id'], $rows));

        return array_map(static function (array $row) use ($actors): Alert {
            $actorId = (int) $row['actor_id'];
            return new Alert(
                id: (int) $row['id'],
                userId: (int) $row['user_id'],
                actor: $actorId > 0 ? ($actors[$actorId] ?? UserSummary::guest((string) $row['actor_name'])) : null,
                type: AlertType::tryFrom((string) $row['alert_type']) ?? AlertType::Reply,
                contentType: (string) $row['content_type'],
                contentId: (int) $row['content_id'],
                data: self::decode($row['data'] ?? null),
                createdAt: (int) $row['created_at'],
                viewedAt: (int) $row['viewed_at'],
                readAt: (int) $row['read_at'],
            );
        }, $rows);
    }

    public function count(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$userId]);
    }

    public function markAllViewed(int $userId): void
    {
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($userId, $now): void {
            $db->execute('UPDATE alerts SET viewed_at = ? WHERE user_id = ? AND viewed_at = 0', [$now, $userId]);
            $db->update('users', ['alerts_unread' => 0], ['id' => $userId]);
        });
    }

    /**
     * Marks unseen alerts about one piece of content as seen (e.g. on visiting a thread).
     *
     * @return int number of alerts that became viewed
     */
    /**
     * @param int|list<int> $contentId one item, or several of the same type (the posts on a page)
     */
    public function markContentViewed(int $userId, string $contentType, int|array $contentId): int
    {
        $ids = is_int($contentId) ? [$contentId] : $contentId;
        if ($ids === []) {
            return 0;
        }
        $now = $this->clock->timestamp();
        return $this->db->transaction(function (Connection $db) use ($userId, $contentType, $ids, $now): int {
            $changed = $db->execute(
                'UPDATE alerts SET viewed_at = ?, read_at = ? WHERE user_id = ? AND content_type = ? AND content_id IN (?) AND viewed_at = 0',
                [$now, $now, $userId, $contentType, $ids],
            );
            if ($changed > 0) {
                $db->execute('UPDATE users SET alerts_unread = CASE WHEN alerts_unread > ? THEN alerts_unread - ? ELSE 0 END WHERE id = ?', [$changed, $changed, $userId]);
            }
            return $changed;
        });
    }

    /**
     * Marks some of a member's alerts as seen; ids of other members' alerts
     * change nothing.
     *
     * @param list<int> $ids
     * @return int number of alerts that became viewed
     */
    public function markViewed(int $userId, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $now = $this->clock->timestamp();
        return $this->db->transaction(function (Connection $db) use ($userId, $ids, $now): int {
            $changed = $db->execute('UPDATE alerts SET viewed_at = ? WHERE user_id = ? AND id IN (?) AND viewed_at = 0', [$now, $userId, $ids]);
            if ($changed > 0) {
                $db->execute('UPDATE users SET alerts_unread = CASE WHEN alerts_unread > ? THEN alerts_unread - ? ELSE 0 END WHERE id = ?', [$changed, $changed, $userId]);
            }
            return $changed;
        });
    }

    /** How many of the member's alerts are unseen, as the badge shows it. */
    public function unviewedCount(int $userId): int
    {
        return (int) $this->db->scalar('SELECT alerts_unread FROM users WHERE id = ?', [$userId]);
    }

    public function markRead(int $userId, int $alertId): void
    {
        $this->db->execute('UPDATE alerts SET read_at = ? WHERE id = ? AND user_id = ? AND read_at = 0', [$this->clock->timestamp(), $alertId, $userId]);
    }

    public function prune(int $olderThanDays = 60): int
    {
        return $this->db->execute('DELETE FROM alerts WHERE created_at < ?', [$this->clock->timestamp() - $olderThanDays * 86400]);
    }

    /**
     * @param array<string, scalar> $data
     */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, scalar>
     */
    private static function decode(mixed $json): array
    {
        $data = [];
        foreach (Value::map(is_string($json) && $json !== '' ? json_decode($json, true) : null) as $key => $value) {
            if (is_scalar($value)) {
                $data[$key] = $value;
            }
        }
        return $data;
    }
}
