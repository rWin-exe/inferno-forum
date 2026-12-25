<?php

declare(strict_types=1);

namespace Inferno\Webhook;

final readonly class Webhook
{
    /**
     * @param list<WebhookEvent> $events
     */
    public function __construct(
        public int $id,
        public string $url,
        public array $events,
        public bool $isActive,
        public int $createdAt,
        /** Deliveries that failed one after the other. */
        public int $failures = 0,
        /** Why the board turned the webhook off; '' when it did not. */
        public string $disabledReason = '',
        public int $disabledAt = 0,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['url'],
            array_values(array_filter(array_map(WebhookEvent::tryFrom(...), explode(',', (string) $row['events'])))),
            (bool) $row['is_active'],
            (int) $row['created_at'],
            (int) ($row['failures'] ?? 0),
            (string) ($row['disabled_reason'] ?? ''),
            (int) ($row['disabled_at'] ?? 0),
        );
    }

    public function wants(WebhookEvent $event): bool
    {
        return $event === WebhookEvent::Ping || in_array($event, $this->events, true);
    }
}
