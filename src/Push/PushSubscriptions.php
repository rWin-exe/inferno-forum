<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\View\Runtime;

/**
 * Members' push subscriptions. An endpoint belongs to one browser profile:
 * subscribing again from it (also as another member) replaces the entry.
 * Each subscription remembers the browser it was made in (see
 * SignInAlerts::browserHash()): signing out there ends it, and so does
 * signing out everywhere else, so a session someone took over for a moment
 * does not keep receiving the member's notifications.
 */
final readonly class PushSubscriptions
{
    /** More would only mean old browsers nobody uses any more. */
    public const int MAX_PER_MEMBER = 10;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private PushEndpoints $endpoints,
    ) {
    }

    /**
     * Stores a subscription as the browser reports it (PushSubscription.toJSON()).
     *
     * @param array<array-key, mixed> $subscription as sent by the browser
     * @param string $device a label from device()
     * @param string $browserHash the browser it was made in, from SignInAlerts::browserHash()
     */
    public function subscribe(int $userId, array $subscription, string $device, string $browserHash = ''): PushSubscription
    {
        [$endpoint, $publicKey, $authSecret] = $this->validate($subscription);
        $hash = hash('sha256', $endpoint);
        $this->db->transaction(function (Connection $db) use ($userId, $endpoint, $hash, $publicKey, $authSecret, $device, $browserHash): void {
            $db->delete('push_subscriptions', ['endpoint_hash' => $hash]);
            $db->insert('push_subscriptions', [
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'endpoint_hash' => $hash,
                'public_key' => Base64Url::encode($publicKey),
                'auth_secret' => Base64Url::encode($authSecret),
                'device' => mb_substr($device, 0, 100),
                'browser_hash' => $browserHash,
                'created_at' => $this->clock->timestamp(),
            ]);
            // Only the newest subscriptions of a member are kept.
            $old = array_slice($db->column('SELECT id FROM push_subscriptions WHERE user_id = ? ORDER BY created_at DESC, id DESC', [$userId]), self::MAX_PER_MEMBER);
            if ($old !== []) {
                $db->execute('DELETE FROM push_subscriptions WHERE id IN (?)', [array_map(intval(...), $old)]);
            }
        });
        return $this->findByEndpoint($endpoint) ?? throw new \LogicException('Subscription vanished.');
    }

    /**
     * The browser replaced a subscription (pushsubscriptionchange): the old
     * endpoint, which only that browser knows, proves it is the same one.
     *
     * @param array<array-key, mixed> $subscription as sent by the browser
     */
    public function renew(string $oldEndpoint, array $subscription): ?PushSubscription
    {
        $old = $this->findByEndpoint($oldEndpoint);
        if ($old === null) {
            return null;
        }
        $this->validate($subscription);
        $browser = (string) $this->db->scalar('SELECT browser_hash FROM push_subscriptions WHERE id = ?', [$old->id]);
        $this->delete($old->id);
        return $this->subscribe($old->userId, $subscription, $old->device, $browser);
    }

    public function findByEndpoint(string $endpoint): ?PushSubscription
    {
        $row = $this->db->first('SELECT * FROM push_subscriptions WHERE endpoint_hash = ?', [hash('sha256', $endpoint)]);
        return $row === null ? null : PushSubscription::fromRow($row);
    }

    public function find(int $id): ?PushSubscription
    {
        $row = $this->db->first('SELECT * FROM push_subscriptions WHERE id = ?', [$id]);
        return $row === null ? null : PushSubscription::fromRow($row);
    }

    /**
     * @return list<PushSubscription> newest first
     */
    public function forUser(int $userId): array
    {
        return array_map(PushSubscription::fromRow(...), $this->db->select('SELECT * FROM push_subscriptions WHERE user_id = ? ORDER BY created_at DESC, id DESC', [$userId]));
    }

    public function removeForUser(int $userId, int $id): bool
    {
        return $this->db->delete('push_subscriptions', ['id' => $id, 'user_id' => $userId]) > 0;
    }

    public function removeEndpoint(int $userId, string $endpoint): bool
    {
        return $this->db->delete('push_subscriptions', ['endpoint_hash' => hash('sha256', $endpoint), 'user_id' => $userId]) > 0;
    }

    /** The member signed out in this browser: it stops receiving their notifications. */
    public function removeBrowser(int $userId, string $browserHash): void
    {
        if ($browserHash !== '') {
            $this->db->delete('push_subscriptions', ['user_id' => $userId, 'browser_hash' => $browserHash]);
        }
    }

    /**
     * Ends every subscription of the member except those made in the given
     * browser ('' ends all).
     */
    public function removeOtherBrowsers(int $userId, string $keepBrowserHash): void
    {
        if ($keepBrowserHash === '') {
            $this->db->delete('push_subscriptions', ['user_id' => $userId]);
            return;
        }
        $this->db->execute('DELETE FROM push_subscriptions WHERE user_id = ? AND browser_hash <> ?', [$userId, $keepBrowserHash]);
    }

    public function delete(int $id): void
    {
        $this->db->delete('push_subscriptions', ['id' => $id]);
    }

    public function markSent(int $id): void
    {
        $this->db->update('push_subscriptions', ['last_sent_at' => $this->clock->timestamp()], ['id' => $id]);
    }

    /**
     * @param array<array-key, mixed> $subscription as sent by the browser
     * @return array{0: string, 1: string, 2: string} endpoint, public key, auth secret
     */
    private function validate(array $subscription): array
    {
        $endpoint = $subscription['endpoint'] ?? null;
        $keys = is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
        $publicKey = is_string($keys['p256dh'] ?? null) ? Base64Url::decode($keys['p256dh']) : null;
        $authSecret = is_string($keys['auth'] ?? null) ? Base64Url::decode($keys['auth']) : null;
        if (!is_string($endpoint) || !$this->endpoints->allows($endpoint)) {
            throw new ValidationException(['endpoint' => Runtime::translator()->get('push.error_service')]);
        }
        if ($publicKey === null || P256::publicKey($publicKey) === null || $authSecret === null || strlen($authSecret) !== 16) {
            throw new ValidationException(['keys' => Runtime::translator()->get('push.error_keys')]);
        }
        return [$endpoint, $publicKey, $authSecret];
    }

    /** "Firefox on Windows" from a User-Agent header, for the device list. */
    public static function device(string $userAgent): string
    {
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'Chromium/') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => '',
        };
        $system = match (true) {
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => '',
        };
        return mb_substr(trim($browser . ($browser !== '' && $system !== '' ? ' · ' : '') . $system), 0, 100);
    }
}
