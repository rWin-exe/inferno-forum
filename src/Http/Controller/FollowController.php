<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Profile\FollowService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Support\Str;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * Following members from their profile, and the account page that lists
 * whom the member follows and who follows them.
 */
final class FollowController extends Controller
{
    private const int PER_PAGE = 100;

    public function __construct(
        private readonly FollowService $follows,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
    ) {
    }

    /** Sets the state the form asks for (follow=1 or 0), so a second click changes nothing. */
    #[Post('/members/{id:int}/follow', name: 'member.follow', middleware: [RequireMember::class])]
    public function set(Request $request, Visitor $visitor, int $id): Response
    {
        $user = $visitor->requireMember();
        $visitor->authorize(Permission::ViewProfiles);
        $target = $this->users->find($id) ?? $this->notFound();
        $follow = $request->bool('follow');
        if ($follow !== $this->follows->isFollowing($user->id, $target->id)) {
            // Following brings the member an alert: a burst of them is held back.
            $wait = $this->limiter->hit(RateLimiter::bucket('follow', (string) $user->id), 60, Duration::fromHours(1));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
            }
            if ($follow) {
                try {
                    $this->follows->follow($user, $target);
                    $this->flash($this->t('follow.added', ['name' => $target->username]));
                } catch (ValidationException $e) {
                    $this->flash((string) array_first($e->errors), 'error');
                }
            } else {
                $this->follows->unfollow($user->id, $target->id);
                $this->flash($this->t('follow.removed', ['name' => $target->username]));
            }
        }
        if ($request->string('return') === 'account') {
            return $this->redirectTo('account.following');
        }
        return $this->redirectTo('member', ['id' => $target->id, 'slug' => Str::slug($target->username)]);
    }

    #[Get('/account/following', name: 'account.following', middleware: [RequireMember::class])]
    public function index(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $tab = $request->string('tab') === 'followers' ? 'followers' : 'following';
        $page = $request->page();
        $total = $tab === 'followers' ? $this->follows->followerCount($user->id) : $this->follows->followingCount($user->id);
        return $this->render('account/following', [
            'user' => $user,
            'section' => 'following',
            'tab' => $tab,
            'members' => $this->follows->list($user->id, $tab === 'followers', self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'followingCount' => $tab === 'following' ? $total : $this->follows->followingCount($user->id),
            'followerCount' => $tab === 'followers' ? $total : $this->follows->followerCount($user->id),
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'limit' => FollowService::LIMIT,
            // On the followers list: whom the member follows back.
            'followsBack' => $tab === 'followers' ? array_fill_keys($this->follows->followedIds($user->id), true) : [],
        ]);
    }
}
