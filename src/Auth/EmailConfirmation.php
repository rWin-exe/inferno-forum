<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Mail\Mailer;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Router;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * Confirming e-mail addresses. A link confirms the address it was sent to and
 * no other: after the member changes their address, links sent to the old
 * one stop working. The address a member gives up is told about the change,
 * in case it was not them.
 */
final readonly class EmailConfirmation
{
    private const int LINK_HOURS = 48;

    public function __construct(
        private UserTokens $tokens,
        private UserRepository $users,
        private Mailer $mailer,
        private JobQueue $queue,
        private Settings $settings,
        private Translator $translator,
        private LocaleNegotiator $locales,
        private Router $router,
        private Clock $clock,
    ) {
    }

    /** Sends a link that confirms the member's current address; earlier links stop working. */
    public function send(User $user): void
    {
        $token = $this->tokens->issue($user->id, UserTokens::EMAIL_VERIFY, Duration::fromHours(self::LINK_HOURS), self::canonical($user->email));
        $this->mailer->send($user->email, $this->translator->get('emails.verify_subject', ['board' => $this->settings->string(Setting::BoardTitle)]), 'verify_email', [
            'name' => $user->username,
            'url' => Runtime::address()->origin . $this->router->url('account.verify-email', ['token' => $token]),
        ], $user->username);
    }

    /**
     * The member whose address a link confirms, or null when the link is
     * unknown, used, expired, or for an address the member no longer has.
     */
    public function confirm(string $token): ?User
    {
        $data = $this->tokens->consume($token, UserTokens::EMAIL_VERIFY);
        $user = $data !== null ? $this->users->find($data['user_id']) : null;
        if ($data === null || $user === null) {
            return null;
        }
        return self::sentTo($data['payload'], $user->email) ? $user : null;
    }

    /**
     * Whether a link was sent to this address: links carry the address they
     * were sent to, so that changing it makes them worthless. Links from
     * before addresses were bound to them carry none.
     */
    public static function sentTo(string $payload, string $address): bool
    {
        return $payload === '' || hash_equals($payload, self::canonical($address));
    }

    /** Tells the address a member replaced that it was replaced (the new one is only hinted at). */
    public function notifyPrevious(User $before, string $newAddress): void
    {
        $board = $this->settings->string(Setting::BoardTitle);
        SendMail::queue(
            $this->queue,
            $before->email,
            $before->username,
            $this->locales->forMember($before->locale),
            'emails.email_changed_subject',
            ['board' => $board],
            'email_changed',
            [
                'name' => $before->username,
                'board_name' => $board,
                'new_address' => self::mask($newAddress),
                'at' => $this->clock->timestamp(),
                'contact' => $this->settings->string(Setting::ContactEmail),
                'board_url' => Runtime::address()->origin . $this->router->url('home'),
            ],
            timezone: $before->timezone,
        );
    }

    /** "m•••@example.com": enough for the member to recognise, too little for anyone else. */
    public static function mask(string $address): string
    {
        $at = strrpos($address, '@');
        return $at === false || $at === 0 ? '•••' : mb_substr($address, 0, 1) . '•••' . substr($address, $at);
    }

    /** The form of an address that links are bound to. */
    public static function canonical(string $address): string
    {
        return mb_strtolower(trim($address));
    }
}
