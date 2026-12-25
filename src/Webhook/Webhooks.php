<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Security\Keyring;

/**
 * Stored webhooks and their delivery log. Secrets are needed to sign
 * deliveries, so they are stored encrypted (not hashed) and shown once.
 */
final readonly class Webhooks
{
    /** Failed deliveries in a row after which a webhook is turned off. */
    public const int TURN_OFF_AFTER = 10;

    /** Deliveries are logged for this long. */
    private const int LOG_DAYS = 30;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Keyring $keyring,
    ) {
    }

    /**
     * @param list<WebhookEvent> $events
     * @return array{0: string, 1: int} the secret (only now) and the id
     */
    public function create(string $url, array $events, bool $isActive, int $createdBy): array
    {
        $secret = self::newSecret();
        $id = $this->db->insert('webhooks', [
            'url' => $url,
            'events' => self::eventList($events),
            'secret' => $this->keyring->encrypt('webhook', $secret),
            'is_active' => $isActive,
            'created_by' => $createdBy,
            'created_at' => $this->clock->timestamp(),
        ]);
        return [$secret, $id];
    }

    /**
     * @param list<WebhookEvent> $events
     */
    public function update(int $id, string $url, array $events, bool $isActive): void
    {
        // Turned on again by hand: counted afresh.
        if ($isActive) {
            $this->db->execute("UPDATE webhooks SET failures = 0, disabled_reason = '', disabled_at = 0 WHERE id = ? AND is_active = ?", [$id, false]);
        }
        $this->db->update('webhooks', ['url' => $url, 'events' => self::eventList($events), 'is_active' => $isActive], ['id' => $id]);
    }

    /** A new secret; the old one stops working at once. */
    public function regenerateSecret(int $id): string
    {
        $secret = self::newSecret();
        $this->db->update('webhooks', ['secret' => $this->keyring->encrypt('webhook', $secret)], ['id' => $id]);
        return $secret;
    }

    public function secret(int $id): ?string
    {
        $stored = $this->db->scalar('SELECT secret FROM webhooks WHERE id = ?', [$id]);
        return $stored === null ? null : $this->keyring->decrypt('webhook', (string) $stored);
    }

    public function delete(int $id): void
    {
        $this->db->transaction(static function (Connection $db) use ($id): void {
            $db->delete('webhook_deliveries', ['webhook_id' => $id]);
            $db->delete('webhooks', ['id' => $id]);
        });
    }

    public function find(int $id): ?Webhook
    {
        $row = $this->db->first('SELECT * FROM webhooks WHERE id = ?', [$id]);
        return $row === null ? null : Webhook::fromRow($row);
    }

    /**
     * @return list<Webhook>
     */
    public function all(): array
    {
        return array_map(Webhook::fromRow(...), $this->db->select('SELECT * FROM webhooks ORDER BY id'));
    }

    /**
     * @return list<Webhook>
     */
    public function activeFor(WebhookEvent $event): array
    {
        return array_values(array_filter(
            array_map(Webhook::fromRow(...), $this->db->select('SELECT * FROM webhooks WHERE is_active = 1 ORDER BY id')),
            static fn (Webhook $webhook): bool => $webhook->wants($event),
        ));
    }

    /** Whether any active webhook asks for one of these events. */
    public function areWanted(WebhookEvent ...$events): bool
    {
        return array_any($events, fn (WebhookEvent $event): bool => $this->activeFor($event) !== []);
    }

    /**
     * Records a delivery. Failures one after the other are counted; after
     * TURN_OFF_AFTER of them the webhook is turned off, with the last error
     * as the reason, so that a receiver gone for good stops costing work.
     */
    public function logDelivery(int $webhookId, string $event, string $delivery, int $status, int $durationMs, string $error): void
    {
        $now = $this->clock->timestamp();
        if ($status >= 200 && $status < 400) {
            $this->db->execute('UPDATE webhooks SET failures = 0 WHERE id = ? AND failures > 0', [$webhookId]);
        } else {
            $this->db->execute('UPDATE webhooks SET failures = failures + 1 WHERE id = ?', [$webhookId]);
            $this->db->execute(
                'UPDATE webhooks SET is_active = ?, disabled_reason = ?, disabled_at = ? WHERE id = ? AND is_active = ? AND failures >= ?',
                [false, mb_substr($error !== '' ? $error : "HTTP {$status}", 0, 255), $now, $webhookId, true, self::TURN_OFF_AFTER],
            );
        }
        $this->db->insert('webhook_deliveries', [
            'webhook_id' => $webhookId,
            'event' => $event,
            'delivery' => $delivery,
            'status' => $status,
            'duration_ms' => $durationMs,
            'error' => mb_substr($error, 0, 255),
            'created_at' => $now,
        ]);
    }

    /**
     * @return list<array<string, scalar|null>> newest first
     */
    public function deliveries(int $webhookId, int $limit = 20): array
    {
        return $this->db->select('SELECT * FROM webhook_deliveries WHERE webhook_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit), [$webhookId]);
    }

    public function pruneDeliveries(): int
    {
        return $this->db->execute('DELETE FROM webhook_deliveries WHERE created_at < ?', [$this->clock->timestamp() - self::LOG_DAYS * 86_400]);
    }

    private static function newSecret(): string
    {
        return 'whsec_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * @param list<WebhookEvent> $events
     */
    private static function eventList(array $events): string
    {
        return implode(',', array_map(static fn (WebhookEvent $e): string => $e->value, $events));
    }
}
