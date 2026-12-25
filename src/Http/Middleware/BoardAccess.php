<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\BoardClosedException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\Permission\Permission;
use Inferno\Settings\Setting;
use Inferno\System\MaintenanceMode;
use Override;

/**
 * Enforces the maintenance mode and the board-wide view permission. Signing
 * in and recovering an account always remain reachable, or staff would lock
 * themselves out; members who may not view the board keep their privacy page.
 */
final readonly class BoardAccess implements Middleware
{
    /**
     * Routes that work while the board is closed, so staff can still sign in
     * (and visitors can read the notice in their language, the legal pages
     * and the board's own pages, such as a legal notice, write to the team
     * and unsubscribe from e-mail). Pages keep their own audience: one for members still
     * asks guests to sign in. Form submissions need their own names: an
     * unnamed route never matches here.
     */
    private const array ALWAYS_OPEN = [
        'login', 'login.submit', 'login.two-factor', 'login.two-factor.submit', 'login.passkey.options', 'login.passkey', 'logout',
        'oidc.start', 'oidc.callback',
        'password.forgot', 'password.forgot.submit', 'password.reset', 'password.reset.submit',
        'account.verify-email', 'account.resend-verification', 'language.set', 'theme.set', 'legal.terms', 'legal.privacy', 'page', 'contact', 'contact.submit', 'view-as.stop', 'robots', 'email.unsubscribe', 'email.unsubscribe.submit',
        'manifest', 'service-worker', 'offline', 'push.renew',
        // They say on their own, in a frame on another website, why there is nothing to see.
        'embed.comments', 'embed.start', 'embed.script',
        // The board's own work goes on behind closed doors.
        'cron', 'cron.visit',
    ];

    /** Open on a private board (to join it), but not while the board is closed. */
    private const array OPEN_WHEN_PRIVATE = ['register', 'register.submit', 'oidc.signup', 'oidc.signup.submit', 'invite'];

    /**
     * A signed-in member whose groups may not view the board (a group without
     * rights, or a ban on a private board) can still download their data and
     * delete the account. These pages only ever show the member's own account.
     */
    private const array OPEN_TO_OWN_ACCOUNT = ['account.privacy', 'account.export', 'account.delete', 'account.delete.cancel'];

    public function __construct(
        private Visitor $visitor,
        private MaintenanceMode $maintenance,
        private ContentTranslations $translations,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $route = $request->routeName();
        $open = in_array($route, self::ALWAYS_OPEN, true) || str_starts_with($route, 'asset.');

        if (!$open && $this->maintenance->isOn() && !$this->maintenance->mayUse($this->visitor)) {
            $message = $this->translations->setting(Setting::BoardClosedMessage, $this->maintenance->message());
            throw new BoardClosedException($message, $this->maintenance->reopensAt(), $this->maintenance->retryAfter());
        }
        if ($open || in_array($route, self::OPEN_WHEN_PRIVATE, true) || $this->visitor->can(Permission::ViewBoard)) {
            return $next->handle($request);
        }
        if ($this->visitor->isGuest) {
            throw new LoginRequiredException();
        }
        if (!in_array($route, self::OPEN_TO_OWN_ACCOUNT, true)) {
            throw new HttpException(403, '', phrase: 'errors.board_not_allowed', fixedCode: 'board_not_allowed');
        }
        return $next->handle($request);
    }
}
