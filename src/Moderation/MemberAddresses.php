<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\User\UserSummary;

/**
 * The IP addresses a member used (for posts, private messages and signing
 * in), and the other accounts that used the same ones: a second account to
 * get round a ban often gives itself away like this. Shared addresses are a
 * hint, not proof; a household, a school or a mobile network shares one too.
 *
 * Addresses are kept only as long as the board keeps them at all (see the IP
 * retention setting); sign-ins are kept for 90 days.
 */
final readonly class MemberAddresses
{
    public const int MAX_ADDRESSES = 20;
    public const int MAX_ACCOUNTS = 20;
    /** Fewer messages than this, and a younger account than the next, could be a spammer's next account. */
    private const int ESTABLISHED_MESSAGES = 5;
    private const int ESTABLISHED_DAYS = 30;

    public function __construct(
        private Connection $db,
        private NodeRepository $nodes,
        private Clock $clock,
    ) {
    }

    /** Whoever manages members may see addresses here, and whoever may see them in every forum. */
    public function canView(Visitor $visitor): bool
    {
        if ($visitor->can(Permission::AdminMembers)) {
            return true;
        }
        $forums = array_filter($this->nodes->tree()->all(), static fn (Node $node): bool => $node->type === NodeType::Forum);
        return $forums !== [] && array_all($forums, static fn (Node $node): bool => $visitor->can(Permission::ModViewIps, $node->id));
    }

    /**
     * The member's addresses, last used first.
     *
     * @return list<array{ip: string, posts: int, messages: int, sign_ins: int, first_at: int, last_at: int}>
     */
    public function addresses(int $userId): array
    {
        $addresses = [];
        $sources = [
            'posts' => "SELECT ip, COUNT(*) AS uses, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM posts WHERE user_id = ? AND ip <> '' GROUP BY ip",
            'messages' => "SELECT ip, COUNT(*) AS uses, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM conversation_messages WHERE user_id = ? AND ip <> '' GROUP BY ip",
            'sign_ins' => "SELECT ip, COUNT(*) AS uses, MIN(created_at) AS first_at, MAX(created_at) AS last_at FROM login_log WHERE user_id = ? AND success = 1 AND ip <> '' GROUP BY ip",
        ];
        foreach ($sources as $source => $sql) {
            foreach ($this->db->select($sql, [$userId]) as $row) {
                $ip = (string) $row['ip'];
                $address = $addresses[$ip] ?? ['ip' => $ip, 'posts' => 0, 'messages' => 0, 'sign_ins' => 0, 'first_at' => PHP_INT_MAX, 'last_at' => 0];
                $address[$source] = (int) $row['uses'];
                $address['first_at'] = min($address['first_at'], (int) $row['first_at']);
                $address['last_at'] = max($address['last_at'], (int) $row['last_at']);
                $addresses[$ip] = $address;
            }
        }
        $addresses = array_values($addresses);
        usort($addresses, static fn (array $a, array $b): int => [$b['last_at'], $a['ip']] <=> [$a['last_at'], $b['ip']]);
        return array_slice($addresses, 0, self::MAX_ADDRESSES);
    }

    /**
     * Those of the addresses that established members use too, so that they
     * are probably a shared connection. An account nobody knows yet says
     * nothing about that: spammers often have several.
     *
     * @param list<string> $ips
     * @return list<string>
     */
    public function usedByEstablished(int $exceptUserId, array $ips): array
    {
        $found = [];
        foreach (['posts' => '', 'conversation_messages' => '', 'login_log' => 'a.success = 1 AND '] as $table => $condition) {
            $left = array_values(array_diff($ips, $found));
            if ($left === []) {
                break;
            }
            $found = [...$found, ...array_map(strval(...), $this->db->column(
                "SELECT DISTINCT a.ip FROM {$table} a INNER JOIN users u ON u.id = a.user_id
                  WHERE {$condition}a.ip IN (?) AND a.user_id <> ? AND u.is_banned = ? AND (u.is_staff = ? OR u.message_count >= ? OR u.created_at < ?)",
                [$left, $exceptUserId, false, true, self::ESTABLISHED_MESSAGES, $this->establishedSince()],
            ))];
        }
        return $found;
    }

    private function establishedSince(): int
    {
        return $this->clock->timestamp() - self::ESTABLISHED_DAYS * 86_400;
    }

    /**
     * Other accounts that used any of these addresses, those sharing the
     * most first.
     *
     * @param list<string> $ips
     * @return list<array{member: UserSummary, ips: list<string>, last_at: int, banned: bool, established: bool, state: string}>
     */
    public function sharedWith(int $userId, array $ips): array
    {
        if ($ips === []) {
            return [];
        }
        $accounts = [];
        foreach ([
            'SELECT user_id, ip, MAX(created_at) AS last_at FROM posts WHERE ip IN (?) AND user_id <> 0 AND user_id <> ? GROUP BY user_id, ip',
            'SELECT user_id, ip, MAX(created_at) AS last_at FROM conversation_messages WHERE ip IN (?) AND user_id <> 0 AND user_id <> ? GROUP BY user_id, ip',
            'SELECT user_id, ip, MAX(created_at) AS last_at FROM login_log WHERE ip IN (?) AND success = 1 AND user_id <> 0 AND user_id <> ? GROUP BY user_id, ip',
        ] as $sql) {
            foreach ($this->db->select($sql, [$ips, $userId]) as $row) {
                $id = (int) $row['user_id'];
                $accounts[$id]['ips'][(string) $row['ip']] = true;
                $accounts[$id]['last_at'] = max($accounts[$id]['last_at'] ?? 0, (int) $row['last_at']);
            }
        }
        if ($accounts === []) {
            return [];
        }
        uksort($accounts, static fn (int $a, int $b): int => [count($accounts[$b]['ips']), $accounts[$b]['last_at'], $a] <=> [count($accounts[$a]['ips']), $accounts[$a]['last_at'], $b]);
        $accounts = array_slice($accounts, 0, self::MAX_ACCOUNTS, true);

        $members = [];
        foreach ($this->db->select(
            'SELECT u.id, u.username, u.avatar_version, u.is_banned, u.is_staff, u.message_count, u.created_at, u.state, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE u.id IN (?)',
            [array_keys($accounts)],
        ) as $row) {
            $members[(int) $row['id']] = $row;
        }
        $shared = [];
        foreach ($accounts as $id => $account) {
            if (!isset($members[$id])) {
                continue;
            }
            $ipList = array_map(strval(...), array_keys($account['ips']));
            sort($ipList);
            $shared[] = [
                'member' => UserSummary::fromRow($members[$id]),
                'ips' => $ipList,
                'last_at' => $account['last_at'],
                'banned' => (bool) $members[$id]['is_banned'],
                'established' => (bool) $members[$id]['is_staff'] || (int) $members[$id]['message_count'] >= self::ESTABLISHED_MESSAGES || (int) $members[$id]['created_at'] < $this->establishedSince(),
                'state' => (string) $members[$id]['state'],
            ];
        }
        return $shared;
    }
}
