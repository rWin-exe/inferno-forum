<?php

declare(strict_types=1);

namespace Inferno\Member;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Request;
use Inferno\Kernel\Clock;
use Inferno\Security\IpAddress;
use Inferno\Security\Keyring;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Records "who's online" activity: what a visitor looked at last. Guests,
 * who have no session to remember when they were last recorded, are throttled
 * through a cheap primary-key read, so crawlers and busy guests do not turn
 * every page view into a database write.
 *
 * A guest is stored under a keyed hash of their address and browser that
 * changes every day, and without the address itself: the list only needs to
 * tell guests apart. A network (an IPv4 address or IPv6 /64) adds at most 20
 * new guests a minute, so changing the browser name on every request does not
 * fill the table.
 */
final readonly class ActivityRecorder
{
    /** Seconds between two records of the same visitor. */
    public const int INTERVAL = 30;
    private const int NEW_GUESTS_PER_MINUTE = 20;

    private const string ROBOTS = '/(googlebot|bingbot|yandex(?:bot)?|baiduspider|duckduckbot|slurp|applebot|petalbot|ahrefsbot|semrushbot|mj12bot|facebookexternalhit|gptbot|claudebot|bytespider|ccbot|crawler|spider|bot\b)/i';

    public function __construct(private Connection $db, private Clock $clock, private Keyring $keyring, private RateLimiter $limiter)
    {
    }

    /**
     * @param array<string, int> $params the route's numeric parameters (which thread, which forum)
     */
    public function guest(Request $request, string $route, array $params): void
    {
        $key = $this->guestKey($request);
        $last = $this->db->scalar('SELECT last_activity_at FROM visitor_activity WHERE visitor_key = ?', [$key]);
        if ((int) $last > $this->clock->timestamp() - self::INTERVAL) {
            return;
        }
        if ($last === null && $this->limiter->hit(RateLimiter::bucket('online-guests', IpAddress::subnet($request->ip())), self::NEW_GUESTS_PER_MINUTE, Duration::fromMinutes(1)) !== null) {
            return;
        }
        $this->store($key, 0, $request, $route, $params);
    }

    /**
     * The row a visitor's activity is stored under: one per member, one
     * per guest browser (IP and user agent).
     */
    public function keyFor(Visitor $visitor, Request $request): string
    {
        return $visitor->isGuest ? $this->guestKey($request) : 'u:' . $visitor->id;
    }

    /**
     * The place a page puts its visitor in for "reading this thread" and "in
     * this forum", or '' for every other page. Members who move to another
     * place are recorded at once, without waiting for the interval, so these
     * lists do not show them where they were half a minute ago.
     *
     * @param array<string, int> $params
     */
    public static function place(string $route, array $params): string
    {
        $id = $params['id'] ?? 0;
        return $id > 0 && ($route === 'thread' || $route === 'forum') ? $route . ':' . $id : '';
    }

    private function guestKey(Request $request): string
    {
        $day = intdiv($this->clock->timestamp(), 86_400);
        return 'g:' . substr(bin2hex($this->keyring->mac('online-guest', $day . '|' . $request->ip() . '|' . $request->userAgent())), 0, 40);
    }

    /**
     * Members are throttled by the caller, through their session.
     *
     * @param array<string, int> $params
     */
    public function member(int $userId, Request $request, string $route, array $params): void
    {
        $this->store('u:' . $userId, $userId, $request, $route, $params);
        $this->db->execute('UPDATE users SET last_activity_at = ? WHERE id = ?', [$this->clock->timestamp(), $userId]);
    }

    /**
     * @param array<string, int> $params
     */
    private function store(string $key, int $userId, Request $request, string $route, array $params): void
    {
        $robot = preg_match(self::ROBOTS, $request->userAgent(), $m) === 1 ? strtolower($m[1]) : '';
        [$threadId, $nodeId] = $this->location($route, $params);
        $this->db->upsert('visitor_activity', [
            'visitor_key' => $key,
            'user_id' => $userId,
            // Guests' addresses are not kept; members' are, for the team, as elsewhere.
            'ip' => $userId > 0 ? $request->ip() : '',
            'is_robot' => $robot !== '',
            'robot_name' => mb_substr($robot, 0, 50),
            'route' => mb_substr($route, 0, 100),
            'route_params' => mb_substr(json_encode($params, JSON_THROW_ON_ERROR), 0, 255),
            'thread_id' => $threadId,
            'node_id' => $nodeId,
            'last_activity_at' => $this->clock->timestamp(),
        ], ['visitor_key']);
    }

    /**
     * The thread and forum a page belongs to, for "reading this thread" and
     * "in this forum": a thread counts for its forum too.
     *
     * @param array<string, int> $params
     * @return array{0: int, 1: int}
     */
    private function location(string $route, array $params): array
    {
        $id = $params['id'] ?? 0;
        if ($id <= 0) {
            return [0, 0];
        }
        return match ($route) {
            'thread' => [$id, (int) $this->db->scalar('SELECT node_id FROM threads WHERE id = ?', [$id])],
            'forum' => [0, $id],
            default => [0, 0],
        };
    }
}
