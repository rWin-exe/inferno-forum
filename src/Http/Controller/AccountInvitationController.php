<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Invitation\Invitation;
use Inferno\Invitation\Invitations;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\QrCode;
use Inferno\User\RegistrationMode;
use Inferno\Validation\Field;
use Inferno\View\SafeHtml;
use Time\Duration;

/**
 * The invitations a member gives out, where their group may: making one,
 * passing its link on, seeing who came, and withdrawing it. The list stays
 * open to a member who has invitations but may not make more.
 */
#[RouteGroup(prefix: '/account/invitations', name: 'account.invitations', middleware: [RequireMember::class])]
final class AccountInvitationController extends Controller
{
    private const int CREATED_PER_HOUR = 30;

    public function __construct(
        private readonly Invitations $invitations,
        private readonly Settings $settings,
        private readonly RateLimiter $limiter,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $mayInvite = $visitor->can(Permission::InvitePeople);
        $invitations = $this->invitations->of($user->id);
        if ($invitations === [] && !$mayInvite) {
            throw new ForbiddenException($this->t('invitations.not_allowed'));
        }
        $left = $mayInvite ? $this->invitations->left($visitor) : 0;
        return $this->render('account/invitations', [
            'user' => $user,
            'section' => 'invitations',
            'invitations' => $invitations,
            'members' => $this->invitations->invitedBy($user->id),
            'mayInvite' => $mayInvite,
            'closed' => RegistrationMode::of($this->settings) === RegistrationMode::Closed,
            'left' => $left,
            'limit' => $this->settings->int(Setting::InvitationLimit),
            'peopleMax' => min($left ?? Invitations::PEOPLE_MAX, Invitations::PEOPLE_MAX),
            'days' => Invitations::DAYS,
            'noteMax' => Invitations::NOTE_MAX,
        ]);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::InvitePeople);
        $input = $this->validate($request, [
            'note' => Field::textarea()->max(Invitations::NOTE_MAX),
            'days' => Field::choice(Invitations::DAYS)->default('14'),
            'people' => Field::int()->min(1)->max(Invitations::PEOPLE_MAX)->default(1),
        ]);
        $wait = $this->limiter->hit(RateLimiter::bucket('invite', (string) $visitor->id), self::CREATED_PER_HOUR, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $invitation = $this->invitations->invite($visitor, $input->string('note'), (int) $input->string('days'), $input->int('people'));
        $this->flash($this->t('invitations.created'));
        return $this->redirectTo('account.invitations', fragment: 'invitation-' . $invitation->id);
    }

    #[Post('/{id:int}/revoke', name: '.revoke')]
    public function revoke(Visitor $visitor, int $id): Response
    {
        if ($this->invitations->revoke($this->own($visitor, $id))) {
            $this->flash($this->t('invitations.revoked'));
        }
        return $this->redirectTo('account.invitations');
    }

    /** The invitation as a page to show on a screen or to print, with its link as a QR code. */
    #[Get('/{id:int}/qr', name: '.qr')]
    public function qr(Visitor $visitor, int $id): Response
    {
        $listed = $this->invitations->listedOne($this->own($visitor, $id));
        return $this->render('invitations/qr', [
            'listed' => $listed,
            'qr' => new SafeHtml(QrCode::svg($listed->url, 'M', $this->t('invitations.qr_label'))),
            'back' => $this->url('account.invitations'),
        ]);
    }

    private function own(Visitor $visitor, int $id): Invitation
    {
        $invitation = $this->invitations->find($id);
        return $invitation !== null && !$invitation->forBoard && $invitation->createdBy === $visitor->id ? $invitation : $this->notFound();
    }
}
