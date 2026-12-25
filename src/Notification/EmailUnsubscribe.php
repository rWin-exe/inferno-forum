<?php

declare(strict_types=1);

namespace Inferno\Notification;

use Inferno\Security\Keyring;

use function Inferno\View\absolute_route;

/**
 * Unsubscribe links for notification e-mails: a signed token per member,
 * the RFC 2369 List-Unsubscribe header and RFC 8058 one-click support, so
 * mail programs offer an "unsubscribe" button that works without signing in.
 * The token can only turn notification e-mails off.
 */
final readonly class EmailUnsubscribe
{
    /** The e-mails about what a member missed, which can be stopped on their own (?list=missed). */
    public const string MISSED = 'missed';

    public function __construct(private Keyring $keyring)
    {
    }

    public function token(int $userId): string
    {
        return $userId . '-' . $this->mac($userId);
    }

    public function userId(string $token): ?int
    {
        [$id, $mac] = array_pad(explode('-', $token, 2), 2, '');
        return ctype_digit($id) && hash_equals($this->mac((int) $id), $mac) ? (int) $id : null;
    }

    /**
     * @param string $list '' for all notification e-mails, or MISSED
     * @return array<string, string>
     */
    public function headers(int $userId, string $list = ''): array
    {
        return [
            'List-Unsubscribe' => '<' . absolute_route('email.unsubscribe', ['token' => $this->token($userId)], $list === '' ? [] : ['list' => $list]) . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    private function mac(int $userId): string
    {
        return substr(bin2hex($this->keyring->mac('url', 'email-unsubscribe:' . $userId)), 0, 32);
    }
}
