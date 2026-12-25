<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Database\Connection;
use Inferno\Queue\Handlers\SendPush;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Queues push notifications: one job per browser, so a slow or failing
 * push service delays and retries only its own deliveries.
 */
final readonly class PushService
{
    public function __construct(
        private Connection $db,
        private JobQueue $queue,
        private Settings $settings,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool(Setting::PushNotifications);
    }

    public function alertCreated(int $userId, int $alertId): void
    {
        $this->queueFor([$userId], SendPush::ALERT, $alertId);
    }

    /**
     * @param list<int> $recipientIds
     */
    public function messageSent(array $recipientIds, int $messageId): void
    {
        $this->queueFor($recipientIds, SendPush::MESSAGE, $messageId);
    }

    /**
     * @param list<int> $userIds
     */
    private function queueFor(array $userIds, string $kind, int $id): void
    {
        $userIds = array_values(array_filter($userIds, static fn (int $userId): bool => $userId > 0));
        if ($userIds === [] || !$this->enabled()) {
            return;
        }
        foreach ($this->db->column('SELECT id FROM push_subscriptions WHERE user_id IN (?)', [$userIds]) as $subscriptionId) {
            $this->queue->push(SendPush::TYPE, ['subscription' => (int) $subscriptionId, 'kind' => $kind, 'id' => $id]);
        }
    }
}
