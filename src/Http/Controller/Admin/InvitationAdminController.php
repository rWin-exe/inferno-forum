<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Invitation\Invitation;
use Inferno\Invitation\Invitations;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\QrCode;
use Inferno\User\RegistrationMode;
use Inferno\Validation\Field;
use Inferno\View\SafeHtml;

/**
 * Links of the board that bring new members, for an event, a class or a
 * club; and the invitations members gave out, which can be withdrawn here.
 */
#[RouteGroup(prefix: '/admin/invitations', name: 'admin.invitations', middleware: [RequireAdmin::class])]
final class InvitationAdminController extends Controller
{
    private const int PER_PAGE = 25;
    /** People a link of the board can be limited to. */
    private const int PEOPLE_MAX = 100_000;

    public function __construct(
        private readonly Invitations $invitations,
        private readonly PrivilegeGuard $guard,
        private readonly Settings $settings,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $forBoard = $request->string('show') !== 'members';
        $page = $request->page();
        $count = $this->invitations->count($forBoard);
        return $this->render('admin/invitations', [
            'section' => 'invitations',
            'forBoard' => $forBoard,
            'invitations' => $this->invitations->all($forBoard, self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'counts' => ['board' => $forBoard ? $count : $this->invitations->count(true), 'members' => $forBoard ? $this->invitations->count(false) : $count],
            'page' => $page,
            'pages' => max(1, (int) ceil($count / self::PER_PAGE)),
            'mode' => RegistrationMode::of($this->settings),
            'approval' => $this->settings->bool(Setting::ApproveRegistrations),
            'groups' => $this->guard->ordinaryGroups(),
            'days' => Invitations::BOARD_DAYS,
            'noteMax' => Invitations::NOTE_MAX,
            'titleMax' => Invitations::TITLE_MAX,
            'peopleMax' => self::PEOPLE_MAX,
        ]);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(Invitations::TITLE_MAX),
            'note' => Field::textarea()->max(Invitations::NOTE_MAX),
            'days' => Field::choice(Invitations::BOARD_DAYS)->default('30'),
            'people' => Field::int()->min(0)->max(self::PEOPLE_MAX)->default(0),
            'group_id' => Field::int()->min(0)->default(0),
            'skips_approval' => Field::bool(),
        ]);
        $groupId = $input->int('group_id');
        $groups = $this->guard->ordinaryGroups();
        if ($groupId > 0 && !isset($groups[$groupId])) {
            throw new ValidationException(['group_id' => $this->t('invitations.group_not_possible')]);
        }
        $invitation = $this->invitations->createLink(
            $visitor,
            $input->string('title'),
            $input->string('note'),
            (int) $input->string('days'),
            $input->int('people'),
            $groupId,
            $input->bool('skips_approval'),
        );
        $this->log->record($visitor, 'invitation_create', 'invitation', $invitation->id, array_filter([
            'group' => $groups[$groupId] ?? '',
            'days' => (int) $input->string('days'),
            'people' => $input->int('people'),
            'skips_approval' => $input->bool('skips_approval'),
        ]), label: $invitation->title);
        $this->flash($this->t('invitations.created'));
        return $this->redirectTo('admin.invitations', fragment: 'invitation-' . $invitation->id);
    }

    #[Post('/{id:int}/revoke', name: '.revoke')]
    public function revoke(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $invitation = $this->invitation($id);
        if ($this->invitations->revoke($invitation)) {
            // A member's own invitation is about that member: the entry shows in their case file and goes with their account.
            $inviter = $invitation->forBoard ? null : $this->invitations->listedOne($invitation)->creator;
            $this->log->record(
                $visitor,
                'invitation_revoke',
                $invitation->forBoard ? 'invitation' : 'user',
                $invitation->forBoard ? $invitation->id : $invitation->createdBy,
                label: $invitation->forBoard ? $invitation->title : $inviter->username ?? '',
            );
            $this->flash($this->t('invitations.revoked'));
        }
        return $this->redirectTo('admin.invitations', query: ['show' => $invitation->forBoard ? null : 'members']);
    }

    #[Get('/{id:int}/qr', name: '.qr')]
    public function qr(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $invitation = $this->invitation($id);
        if (!$invitation->forBoard) {
            // Whoever comes by a member's link counts as invited by that member: it is theirs to pass on.
            $this->notFound();
        }
        $listed = $this->invitations->listedOne($invitation);
        return $this->render('invitations/qr', [
            'listed' => $listed,
            'qr' => new SafeHtml(QrCode::svg($listed->url, 'M', $this->t('invitations.qr_label'))),
            'back' => $this->url('admin.invitations'),
        ]);
    }

    private function invitation(int $id): Invitation
    {
        return $this->invitations->find($id) ?? $this->notFound();
    }
}
