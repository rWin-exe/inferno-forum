<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Notification\EmailUnsubscribe;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\User\UserRepository;

/**
 * Unsubscribing from notification e-mails from a link in one of them,
 * without signing in. Mail programs send the one-click POST themselves
 * (RFC 8058), so that request carries no CSRF token.
 */
final class NotificationSettingsController extends Controller
{
    public function __construct(
        private readonly EmailUnsubscribe $unsubscribe,
        private readonly UserRepository $users,
    ) {
    }

    #[Get('/email/unsubscribe/{token:token}', name: 'email.unsubscribe')]
    public function confirm(Request $request, string $token): Response
    {
        $user = $this->users->find($this->unsubscribe->userId($token) ?? 0) ?? $this->notFound();
        $missedOnly = $request->string('list') === EmailUnsubscribe::MISSED;
        return $this->render('account/unsubscribe', [
            'token' => $token,
            'name' => $user->username,
            'missedOnly' => $missedOnly,
            'done' => !$user->missedEmail && ($missedOnly || $user->emailFrequency === 'never'),
        ]);
    }

    #[Post('/email/unsubscribe/{token:token}', name: 'email.unsubscribe.submit', csrf: false)]
    public function unsubscribe(Request $request, string $token): Response
    {
        $user = $this->users->find($this->unsubscribe->userId($token) ?? 0) ?? $this->notFound();
        $missedOnly = $request->string('list') === EmailUnsubscribe::MISSED;
        $this->users->update($user->id, ['missed_email' => false] + ($missedOnly ? [] : ['email_frequency' => 'never']));
        if ($request->string('List-Unsubscribe') === 'One-Click') {
            return new Response('', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        return $this->render('account/unsubscribe', ['token' => $token, 'name' => $user->username, 'missedOnly' => $missedOnly, 'done' => true]);
    }
}
