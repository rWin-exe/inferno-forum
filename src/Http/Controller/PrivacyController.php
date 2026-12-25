<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Authenticator;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Mail\Mailer;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Time\Duration;

use function Inferno\View\absolute_route;
use function Inferno\View\date_only;

/**
 * A member's own data: downloading it, and deleting the account.
 */
final class PrivacyController extends Controller
{
    public function __construct(
        private readonly AccountEraser $eraser,
        private readonly DataExporter $exporter,
        private readonly Authenticator $auth,
        private readonly RateLimiter $limiter,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        private readonly Logger $logger,
    ) {
    }

    #[Get('/account/privacy', name: 'account.privacy', middleware: [RequireMember::class])]
    public function show(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        return $this->render('account/privacy', [
            'user' => $user,
            'section' => 'privacy',
            'refusal' => $this->eraser->refusal($user),
            'dueAt' => $this->eraser->dueAt($user),
            'graceDays' => $this->settings->int(Setting::AccountDeletionDays),
            'removesContent' => $this->settings->string(Setting::DeletedMemberContent) === AccountEraser::REMOVE_CONTENT,
        ]);
    }

    #[Post('/account/privacy/export', name: 'account.export', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function export(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $wait = $this->limiter->hit(RateLimiter::bucket('data-export', (string) $user->id), 3, Duration::fromHours(24));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('privacy.export_limit'));
        }
        $path = $this->exporter->export($user);
        try {
            $archive = (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
        $this->logger->info('Personal data exported', ['user_id' => $user->id]);
        $name = 'personal-data-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $user->username) . '-' . gmdate('Y-m-d') . '.zip';
        return new Response($archive, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) strlen($archive),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    #[Post('/account/privacy/delete', name: 'account.delete', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function requestDeletion(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $refusal = $this->eraser->refusal($user);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        if (!$request->bool('understood')) {
            throw new ValidationException(['understood' => $this->t('privacy.confirm_required')]);
        }

        $dueAt = $this->eraser->request($user);
        if ($dueAt === 0) {
            $this->auth->logout($visitor->session, $request);
            $visitor->session->flash('toast', ['type' => 'success', 'message' => $this->t('privacy.deleted_now')]);
            return $this->redirectTo('home');
        }
        $this->mailer->send($user->email, $this->t('emails.deletion_subject', ['board' => $this->settings->string(Setting::BoardTitle)]), 'account_deletion', [
            'name' => $user->username,
            'date' => date_only($dueAt),
            'url' => absolute_route('account.privacy'),
        ], $user->username);
        $this->flash($this->t('privacy.scheduled', ['date' => date_only($dueAt)]));
        return $this->redirectTo('account.privacy');
    }

    #[Post('/account/privacy/cancel', name: 'account.delete.cancel', middleware: [RequireMember::class])]
    public function cancelDeletion(Visitor $visitor): Response
    {
        $this->eraser->cancel($visitor->requireMember());
        $this->flash($this->t('privacy.cancelled'));
        return $this->redirectTo('account.privacy');
    }
}
