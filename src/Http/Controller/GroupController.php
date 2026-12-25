<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\AlertService;
use Inferno\Auth\Visitor;
use Inferno\Group\Group;
use Inferno\Group\GroupAccess;
use Inferno\Group\GroupDirectory;
use Inferno\Group\GroupMembership;
use Inferno\Group\RequestState;
use Inferno\Http\Controller;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Engine;
use Time\Duration;

/**
 * The groups members see: what each is for, who leads it and who is in it;
 * joining and leaving; and for a group's leaders the requests, invitations
 * and members.
 */
final class GroupController extends Controller
{
    private const int PER_PAGE = 30;

    public function __construct(
        private readonly GroupDirectory $groups,
        private readonly GroupMembership $membership,
        private readonly UserRepository $users,
        private readonly AlertService $alerts,
        private readonly RateLimiter $limiter,
        private readonly Engine $view,
    ) {
    }

    #[Get('/groups', name: 'groups')]
    #[CacheForGuests]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ViewProfiles);
        $groups = $this->groups->visibleTo($visitor);
        $ids = array_map(static fn (Group $group): int => $group->id, $groups);
        $standings = $this->membership->standings($visitor, $groups);
        // What waits for the visitor comes first: invitations, then groups with requests to decide.
        $waiting = $this->groups->waitingCounts(array_values(array_filter($ids, static fn (int $id): bool => $standings[$id]->canManage)));
        $rank = static fn (Group $group): int => $standings[$group->id]->isInvited() ? 0 : (isset($waiting[$group->id]) ? 1 : 2);
        usort($groups, static fn (Group $a, Group $b): int => $rank($a) <=> $rank($b));

        return $this->render('groups/index', [
            'groups' => $groups,
            'standings' => $standings,
            'waiting' => $waiting,
            'counts' => $this->groups->memberCounts($ids),
            'leaders' => $this->groups->leaders($ids),
            'html' => array_map(fn (Group $group): string => $this->groups->html($group), array_column($groups, null, 'id')),
        ]);
    }

    #[Get('/groups/{id:int}[/{slug:slug}]', name: 'group')]
    #[CacheForGuests]
    public function show(Request $request, Visitor $visitor, int $id, ?string $slug = null): Response
    {
        $visitor->authorize(Permission::ViewProfiles);
        $group = $this->group($visitor, $id);
        $page = $request->page();
        if ($slug !== $group->slug() && $group->slug() !== '') {
            return $this->redirect($this->url('group', ['id' => $group->id, 'slug' => $group->slug()], ['page' => $page > 1 ? $page : null]), 301);
        }
        if ($visitor->user !== null && $visitor->viewingAs === null) {
            $viewed = $this->alerts->markContentViewed($visitor->id, 'group', $group->id);
            if ($viewed > 0) {
                // The header badge was loaded with the member before this request changed it.
                $this->view->share('alertsUnread', max(0, $visitor->user->alertsUnread - $viewed));
            }
        }

        $standing = $this->membership->standing($visitor, $group);
        // Those in the group see each other, whatever the board's list of members is limited to.
        $showsMembers = $visitor->can(Permission::ViewMemberList) || $standing->isMember || $standing->isLeader || $standing->canManage;
        $count = $this->groups->memberCounts([$group->id])[$group->id] ?? 0;
        $leaders = $this->groups->leaders([$group->id])[$group->id] ?? [];
        $leaderIds = array_map(static fn ($leader): int => $leader->id, $leaders);
        $members = [];
        foreach ($showsMembers ? $this->groups->members($group->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE) : [] as $member) {
            $leads = in_array($member['user']->id, $leaderIds, true);
            $members[] = [...$member, 'leads' => $leads, 'removable' => $this->membership->canRemove($visitor, $standing, $member['user']->id, $member['main'], $leads)];
        }

        return $this->render('groups/show', [
            'group' => $group,
            'html' => $this->groups->html($group),
            'standing' => $standing,
            'count' => $count,
            'leaders' => $leaders,
            'showsMembers' => $showsMembers,
            'members' => $members,
            'page' => $page,
            'pages' => max(1, (int) ceil($count / self::PER_PAGE)),
            'requestCount' => $standing->canManage ? $this->groups->waitingCounts([$group->id])[$group->id] ?? 0 : 0,
            'requests' => $standing->canManage ? $this->groups->waiting($group->id, RequestState::Requested) : [],
            'invitations' => $standing->canManage ? $this->groups->waiting($group->id, RequestState::Invited) : [],
            'noteMax' => GroupMembership::NOTE_MAX,
            'reasonMax' => GroupMembership::REASON_MAX,
        ]);
    }

    #[Post('/groups/{id:int}/join', name: 'group.join', middleware: [RequireMember::class])]
    public function join(Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        $this->throttle($visitor);
        return $this->done($group, $this->membership->join($visitor, $group), 'groups.joined');
    }

    #[Post('/groups/{id:int}/request', name: 'group.request', middleware: [RequireMember::class])]
    public function request(Request $request, Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        $this->throttle($visitor);
        return $this->done($group, $this->membership->request($visitor, $group, $request->string('note')), 'groups.requested');
    }

    #[Post('/groups/{id:int}/withdraw', name: 'group.withdraw', middleware: [RequireMember::class])]
    public function withdraw(Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        return $this->done($group, $this->membership->withdraw($visitor, $group), 'groups.withdrawn');
    }

    #[Post('/groups/{id:int}/refuse', name: 'group.refuse', middleware: [RequireMember::class])]
    public function refuse(Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        return $this->done($group, $this->membership->refuse($visitor, $group), 'groups.refused', leaving: true);
    }

    #[Post('/groups/{id:int}/leave', name: 'group.leave', middleware: [RequireMember::class])]
    public function leave(Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        return $this->done($group, $this->membership->leave($visitor, $group), 'groups.left', leaving: true);
    }

    #[Post('/groups/{id:int}/step-down', name: 'group.step_down', middleware: [RequireMember::class])]
    public function stepDown(Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        return $this->done($group, $this->membership->stepDown($visitor, $group), 'groups.stepped_down', leaving: true);
    }

    #[Post('/groups/{id:int}/requests/{userId:int}/accept', name: 'group.accept', middleware: [RequireMember::class])]
    public function accept(Visitor $visitor, int $id, int $userId): Response
    {
        $group = $this->group($visitor, $id);
        $member = $this->member($userId);
        return $this->done($group, $this->membership->accept($visitor, $group, $member), 'groups.accepted', $member, 'groups.request_gone');
    }

    #[Post('/groups/{id:int}/requests/{userId:int}/decline', name: 'group.decline', middleware: [RequireMember::class])]
    public function decline(Request $request, Visitor $visitor, int $id, int $userId): Response
    {
        $group = $this->group($visitor, $id);
        $member = $this->member($userId);
        return $this->done($group, $this->membership->decline($visitor, $group, $member, $request->string('reason')), 'groups.declined', $member, 'groups.request_gone');
    }

    #[Post('/groups/{id:int}/invite', name: 'group.invite', middleware: [RequireMember::class])]
    public function invite(Request $request, Visitor $visitor, int $id): Response
    {
        $group = $this->group($visitor, $id);
        $this->throttle($visitor, 'group-invite');
        $invited = $this->membership->invite($visitor, $group, $request->string('username'), $request->string('note'));
        return $this->done($group, true, $invited['joined'] ? 'groups.invited_joined' : 'groups.invited', $invited['member']);
    }

    #[Post('/groups/{id:int}/invitations/{userId:int}/revoke', name: 'group.revoke', middleware: [RequireMember::class])]
    public function revoke(Visitor $visitor, int $id, int $userId): Response
    {
        $group = $this->group($visitor, $id);
        $member = $this->member($userId);
        return $this->done($group, $this->membership->revoke($visitor, $group, $member), 'groups.revoked', $member, 'groups.invitation_gone');
    }

    #[Post('/groups/{id:int}/members/{userId:int}/remove', name: 'group.remove', middleware: [RequireMember::class])]
    public function remove(Request $request, Visitor $visitor, int $id, int $userId): Response
    {
        $group = $this->group($visitor, $id);
        $member = $this->member($userId);
        return $this->done($group, $this->membership->remove($visitor, $group, $member, $request->string('reason')), 'groups.removed', $member);
    }

    private function group(Visitor $visitor, int $id): Group
    {
        $group = $this->groups->find($id);
        return $group !== null && $this->groups->canView($visitor, $group) ? $group : $this->notFound();
    }

    private function member(int $id): User
    {
        return $this->users->find($id) ?? $this->notFound();
    }

    /**
     * Back to the group with the outcome, or to all groups when the visitor
     * may just have lost sight of a private one.
     */
    private function done(Group $group, bool $success, string $phrase, ?User $member = null, string $failure = 'groups.not_possible', bool $leaving = false): Response
    {
        $this->flash($this->t($success ? $phrase : $failure, ['group' => $group->title, 'name' => $member->username ?? '']), $success ? 'success' : 'error');
        return $leaving && $group->access === GroupAccess::Private
            ? $this->redirectTo('groups')
            : $this->redirectTo('group', ['id' => $group->id, 'slug' => $group->slug()]);
    }

    private function throttle(Visitor $visitor, string $action = 'group-join'): void
    {
        $wait = $this->limiter->hit(RateLimiter::bucket($action, (string) $visitor->id), 30, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
    }
}
