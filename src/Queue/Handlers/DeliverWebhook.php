<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Kernel\Clock;
use Inferno\Queue\JobHandler;
use Inferno\Queue\RetriesOnSchedule;
use Inferno\Support\Value;
use Inferno\Webhook\WebhookSignature;
use Inferno\Webhook\Webhooks;
use Inferno\Webhook\WebhookTarget;
use Inferno\Webhook\WebhookTransport;
use Override;
use RuntimeException;

/**
 * Delivers one event to one webhook: a signed JSON POST. A 2xx answer
 * completes it; busy or failing receivers (408, 429, 5xx, no answer) are
 * tried again later by the queue; other answers and refused addresses are
 * logged and not retried. Every attempt is logged.
 */
final readonly class DeliverWebhook implements JobHandler, RetriesOnSchedule
{
    /** A receiver that is down for a while gets its events still: after 1, 5, 30, 120 and 720 minutes. */
    public const array RETRY_DELAYS = [60, 300, 1800, 7200, 43200];

    public const string TYPE = 'webhook';

    public function __construct(
        private Webhooks $webhooks,
        private WebhookTarget $target,
        private WebhookTransport $transport,
        private Clock $clock,
    ) {
    }

    #[Override]
    public function handle(array $payload): void
    {
        $webhook = $this->webhooks->find(Value::int($payload['webhook'] ?? null));
        $event = Value::string($payload['event'] ?? null);
        $delivery = Value::string($payload['delivery'] ?? null);
        if ($webhook === null || (!$webhook->isActive && $event !== 'ping')) {
            return;
        }
        $secret = $this->webhooks->secret($webhook->id);
        if ($secret === null) {
            $this->webhooks->logDelivery($webhook->id, $event, $delivery, 0, 0, 'The secret cannot be read (was app.key replaced?). Create a new secret.');
            return;
        }
        $target = $this->target->resolve($webhook->url);
        if ($target === null) {
            $this->webhooks->logDelivery($webhook->id, $event, $delivery, 0, 0, 'Refused: the address does not resolve or is not publicly routable.');
            return;
        }
        $body = json_encode([
            'event' => $event,
            'delivery' => $delivery,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', Value::int($payload['created_at'] ?? null)),
            'data' => $payload['data'] ?? [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $now = $this->clock->timestamp();

        $started = hrtime(true);
        try {
            $status = $this->transport->post($webhook->url, $target, [
                'Content-Type' => 'application/json',
                'X-Inferno-Event' => $event,
                'X-Inferno-Delivery' => $delivery,
                WebhookSignature::HEADER => WebhookSignature::sign($secret, $now, $body),
            ], $body);
        } catch (RuntimeException $e) {
            $this->webhooks->logDelivery($webhook->id, $event, $delivery, 0, self::since($started), $e->getMessage());
            throw $e;
        }
        $this->webhooks->logDelivery($webhook->id, $event, $delivery, $status, self::since($started), '');
        if ($status === 408 || $status === 429 || $status >= 500) {
            throw new RuntimeException("The receiver answered {$status}; trying again later.");
        }
    }

    #[Override]
    public function retryDelays(): array
    {
        return self::RETRY_DELAYS;
    }

    private static function since(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
