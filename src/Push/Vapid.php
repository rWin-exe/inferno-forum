<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Voluntary application server identification (RFC 8292): a short-lived
 * token, signed with the board's push key, that tells the push service who
 * sends and how to reach them.
 */
final readonly class Vapid
{
    /** Push services accept tokens valid for at most 24 hours. */
    public const int LIFETIME = 12 * 3600;

    public function __construct(
        private PushKeys $keys,
        private Settings $settings,
        private Clock $clock,
        #[FromConfig('app.url')] private string $appUrl = '',
    ) {
    }

    /** The Authorization header for a request to $endpoint. */
    public function authorization(string $endpoint): string
    {
        $header = Base64Url::encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $claims = Base64Url::encode(json_encode([
            'aud' => PushEndpoints::audience($endpoint),
            'exp' => $this->clock->timestamp() + self::LIFETIME,
            'sub' => $this->subject(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $signature = P256::sign($header . '.' . $claims, $this->keys->privateKey());
        return 'vapid t=' . $header . '.' . $claims . '.' . Base64Url::encode($signature) . ', k=' . $this->keys->applicationServerKey();
    }

    /** How the push service can contact the board: its contact address, else its address on the web. */
    private function subject(): string
    {
        $email = trim($this->settings->string(Setting::ContactEmail));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:' . $email;
        }
        return rtrim($this->appUrl, '/');
    }
}
