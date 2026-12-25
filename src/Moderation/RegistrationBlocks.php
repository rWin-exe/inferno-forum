<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Security\IpAddress;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;

/**
 * Addresses that may not register for a while, after a spam account came
 * from them.
 *
 * A block covers an IPv4 address, or the /64 network of an IPv6 address,
 * since one connection usually has a whole /64 and can change addresses
 * within it at will. Blocks end by themselves; they last at most a year, and
 * no longer than the board keeps IP addresses. They only stop new accounts:
 * members on a blocked address still sign in and post.
 */
final readonly class RegistrationBlocks
{
    public const int DEFAULT_DAYS = 30;
    public const int MAX_DAYS = 365;
    /** How far back the spam cleaner looks for the addresses an account used. */
    public const int RECENT_DAYS = 30;
    public const int REASON_MAX = 200;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private ModerationLog $log,
        private UserRepository $users,
        private MemberAddresses $addresses,
    ) {
    }

    /** Whether new accounts from this address are refused now. */
    public function blocks(string $ip): bool
    {
        if (!IpAddress::isValid($ip)) {
            return false;
        }
        return $this->db->scalar(
            'SELECT id FROM registration_blocks WHERE ip = ? AND expires_at > ?',
            [IpAddress::subnet($ip), $this->clock->timestamp()],
        ) !== null;
    }

    /** The longest a block may last: a year, and no longer than the board keeps IP addresses. */
    public function maxDays(): int
    {
        $retention = $this->settings->int(Setting::IpRetentionDays);
        return $retention > 0 ? min(self::MAX_DAYS, $retention) : self::MAX_DAYS;
    }

    /**
     * Whether an address can be blocked at all: never this server itself, or
     * an address that stands for no one.
     */
    public static function blockable(string $ip): bool
    {
        return IpAddress::isValid($ip)
            && !IpAddress::inAnyRange($ip, ['127.0.0.0/8', '0.0.0.0/8', '::1/128', '::/128', '::ffff:127.0.0.0/104', '::ffff:0.0.0.0/104']);
    }

    /**
     * What the spam cleaner would block for a member: the addresses they used
     * in the last days, except those established members use too, which are
     * probably a shared connection.
     *
     * @return array{block: list<string>, shared: list<string>}
     */
    public function candidates(int $userId): array
    {
        $since = $this->clock->timestamp() - self::RECENT_DAYS * 86_400;
        $ips = [];
        foreach (['posts', 'conversation_messages', 'profile_posts'] as $table) {
            $ips = [...$ips, ...$this->db->column("SELECT DISTINCT ip FROM {$table} WHERE user_id = ? AND ip <> '' AND created_at >= ? LIMIT 20", [$userId, $since])];
        }
        $ips = [
            ...$ips,
            ...$this->db->column("SELECT DISTINCT ip FROM login_log WHERE user_id = ? AND success = 1 AND ip <> '' AND created_at >= ? LIMIT 20", [$userId, $since]),
            ...$this->db->column("SELECT ip FROM registration_requests WHERE user_id = ? AND ip <> ''", [$userId]),
        ];
        $ips = array_values(array_unique(array_filter(array_map(strval(...), $ips), self::blockable(...))));

        $shared = $this->addresses->usedByEstablished($userId, $ips);
        return ['block' => array_values(array_diff($ips, $shared)), 'shared' => $shared];
    }

    /**
     * Refuses new accounts from these addresses for some days, or longer
     * where a block lasts longer already.
     *
     * @param list<string> $ips
     * @return int how many blocks were added or extended
     */
    public function block(Visitor $by, array $ips, int $days, string $reason, int $userId = 0): int
    {
        $now = $this->clock->timestamp();
        $until = $now + max(1, min($days, $this->maxDays())) * 86_400;
        $reason = mb_substr(trim(Str::clean($reason, multiline: false)), 0, self::REASON_MAX);
        $count = 0;
        $networks = array_values(array_unique(array_map(IpAddress::subnet(...), array_filter($ips, self::blockable(...)))));
        foreach ($networks as $network) {
            $existing = $this->db->first('SELECT id, expires_at FROM registration_blocks WHERE ip = ?', [$network]);
            if ($existing === null) {
                $this->db->insert('registration_blocks', [
                    'ip' => $network,
                    'user_id' => $userId,
                    'reason' => $reason,
                    'created_by_user_id' => $by->id,
                    'created_at' => $now,
                    'expires_at' => $until,
                ]);
                $count++;
            } elseif ((int) $existing['expires_at'] < $until) {
                $this->db->update('registration_blocks', [
                    'user_id' => $userId,
                    'reason' => $reason,
                    'created_by_user_id' => $by->id,
                    'created_at' => $now,
                    'expires_at' => $until,
                ], ['id' => (int) $existing['id']]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * A block a moderator adds by hand.
     *
     * @return bool false when the address cannot be blocked
     */
    public function add(Visitor $by, string $ip, int $days, string $reason): bool
    {
        $ip = trim($ip);
        if (!self::blockable($ip)) {
            return false;
        }
        $this->block($by, [$ip], $days, $reason);
        $this->log->record($by, 'registration_block', 'registration_block', 0, '', 0, array_filter(['days' => max(1, min($days, $this->maxDays())), 'reason' => trim($reason)]));
        return true;
    }

    /**
     * The blocks in force, those ending first at the top. The address itself
     * only for those who may see IP addresses.
     *
     * @return list<array{id: int, ip: string, member: UserSummary|null, reason: string, by: UserSummary|null, created_at: int, expires_at: int}>
     */
    public function active(Visitor $visitor): array
    {
        $rows = $this->db->select(
            'SELECT * FROM registration_blocks WHERE expires_at > ? ORDER BY expires_at, id LIMIT 500',
            [$this->clock->timestamp()],
        );
        $people = $this->users->summaries(array_values(array_filter(array_merge(
            array_map(static fn (array $row): int => (int) $row['user_id'], $rows),
            array_map(static fn (array $row): int => (int) $row['created_by_user_id'], $rows),
        ))));
        $showIps = $this->addresses->canView($visitor);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'ip' => $showIps ? (string) $row['ip'] : '',
            'member' => $people[(int) $row['user_id']] ?? null,
            'reason' => (string) $row['reason'],
            'by' => $people[(int) $row['created_by_user_id']] ?? null,
            'created_at' => (int) $row['created_at'],
            'expires_at' => (int) $row['expires_at'],
        ], $rows);
    }

    public function count(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM registration_blocks WHERE expires_at > ?', [$this->clock->timestamp()]);
    }

    /** Ends a block early. */
    public function lift(Visitor $by, int $id): bool
    {
        $row = $this->db->first('SELECT user_id, reason FROM registration_blocks WHERE id = ?', [$id]);
        if ($row === null || $this->db->delete('registration_blocks', ['id' => $id]) === 0) {
            return false;
        }
        $member = (int) $row['user_id'] > 0 ? $this->users->find((int) $row['user_id']) : null;
        $this->log->record($by, 'registration_unblock', 'registration_block', $id, $member->username ?? '', $member->id ?? 0, array_filter(['reason' => (string) $row['reason']]));
        return true;
    }

    /** Removes the blocks that have ended. Run daily by cron. */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM registration_blocks WHERE expires_at <= ?', [$this->clock->timestamp()]);
    }
}
