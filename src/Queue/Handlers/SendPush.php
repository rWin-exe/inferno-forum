<?php

declare(strict_types=1);

namespace Inferno\Queue\Handlers;

use Inferno\Alert\AlertService;
use Inferno\Appearance\AppearanceService;
use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Push\PushEncryption;
use Inferno\Push\PushService;
use Inferno\Push\PushSubscription;
use Inferno\Push\PushSubscriptions;
use Inferno\Push\PushTransport;
use Inferno\Push\Vapid;
use Inferno\Queue\JobHandler;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Override;
use RuntimeException;

use function Inferno\View\absolute_asset;
use function Inferno\View\absolute_route;

/**
 * Delivers one push notification to one browser: a new alert or a new
 * private message, written in the member's language and encrypted for that
 * browser. Nothing is sent when the member has seen it in the meantime.
 * Subscriptions the push service reports as gone are removed; when the
 * service is busy or down, the job is tried again later.
 */
final readonly class SendPush implements JobHandler
{
    public const string TYPE = 'push';
    public const string ALERT = 'alert';
    public const string MESSAGE = 'message';

    /** How long a push service keeps a notification for a browser that is offline. */
    private const int TIME_TO_LIVE = 86_400;

    public function __construct(
        private PushSubscriptions $subscriptions,
        private PushTransport $transport,
        private Vapid $vapid,
        private PushService $push,
        private AlertService $alerts,
        private Connection $db,
        private Translator $translator,
        private LocaleNegotiator $locales,
        private Settings $settings,
        private Logger $logger,
        private AppearanceService $appearance,
        private ContentTranslations $translations,
    ) {
    }

    #[Override]
    public function handle(array $payload): void
    {
        $subscription = $this->subscriptions->find(Value::int($payload['subscription'] ?? null));
        if ($subscription === null || !$this->push->enabled()) {
            return;
        }
        $member = $this->db->first("SELECT id, locale FROM users WHERE id = ? AND state = 'valid' AND is_banned = 0", [$subscription->userId]);
        if ($member === null) {
            return;
        }
        $previous = $this->translator->locale();
        $this->translator->setLocale($this->locales->forMember((string) $member['locale']));
        try {
            $notification = match ($payload['kind'] ?? null) {
                self::ALERT => $this->alert($subscription->userId, Value::int($payload['id'] ?? null)),
                self::MESSAGE => $this->message($subscription->userId, Value::int($payload['id'] ?? null)),
                default => throw new \InvalidArgumentException('Invalid push job.'),
            };
        } finally {
            $this->translator->setLocale($previous);
        }
        if ($notification !== null) {
            $this->deliver($subscription, $notification);
        }
    }

    /**
     * @param array<string, string|int> $notification
     */
    private function deliver(PushSubscription $subscription, array $notification): void
    {
        $body = PushEncryption::encrypt(
            json_encode($notification, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $subscription->publicKey,
            $subscription->authSecret,
        );
        $status = $this->transport->post($subscription->endpoint, [
            'Authorization' => $this->vapid->authorization($subscription->endpoint),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => (string) self::TIME_TO_LIVE,
            'Urgency' => 'normal',
        ], $body);

        if ($status >= 200 && $status < 300) {
            $this->subscriptions->markSent($subscription->id);
        } elseif ($status === 404 || $status === 410) {
            // The browser unsubscribed or the subscription expired.
            $this->subscriptions->delete($subscription->id);
        } elseif ($status === 429 || $status >= 500 || $status === 0) {
            throw new RuntimeException("The push service answered {$status}; trying again later.");
        } else {
            // A request the service will not accept as it is (bad token, too large): retrying cannot help.
            $this->logger->warning("Push service refused a notification for subscription {$subscription->id} with status {$status}.");
        }
    }

    /**
     * @return array<string, string|int>|null
     */
    private function alert(int $userId, int $alertId): ?array
    {
        $alert = $this->alerts->find($userId, $alertId);
        if ($alert === null || $alert->viewedAt > 0) {
            return null;
        }
        return $this->notification($alert->text($this->translator, $this->translations), absolute_route('alert.go', ['id' => $alert->id]), 'alert-' . $alert->id, $alert->createdAt);
    }

    /**
     * @return array<string, string|int>|null
     */
    private function message(int $userId, int $messageId): ?array
    {
        $row = $this->db->first(
            'SELECT m.id, m.username, m.created_at, c.title FROM conversation_messages m
             INNER JOIN conversations c ON c.id = m.conversation_id
             INNER JOIN conversation_participants p ON p.conversation_id = c.id AND p.user_id = ?
             WHERE m.id = ? AND p.state = ? AND p.is_unread = 1',
            [$userId, $messageId, 'active'],
        );
        if ($row === null) {
            return null;
        }
        return $this->notification(
            $this->translator->get('push.new_message', ['name' => (string) $row['username'], 'title' => (string) $row['title']]),
            absolute_route('conversation.message', ['id' => (int) $row['id']]),
            'message-' . (int) $row['id'],
            (int) $row['created_at'],
        );
    }

    /**
     * What the service worker shows (see resources/js/sw.js).
     *
     * @return array<string, string|int>
     */
    private function notification(string $body, string $url, string $tag, int $time): array
    {
        return [
            'title' => $this->settings->string(Setting::BoardTitle),
            'body' => $body,
            'url' => $url,
            'tag' => $tag,
            'icon' => $this->appearance->iconUrl('192') ?? absolute_asset('img/app-icon-192.png'),
            'badge' => absolute_asset('img/app-badge.png'),
            'timestamp' => $time * 1000,
        ];
    }
}
