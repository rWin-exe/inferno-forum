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
use Inferno\Permission\Permission;
use Inferno\Profile\ProfilePost;
use Inferno\Profile\ProfilePostService;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Support\Str;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\Validation\Field;
use Time\Duration;

/**
 * Writing, deleting and reporting profile posts. They are shown on the
 * member's profile (MemberController); a link to one leads to its page there.
 */
final class ProfilePostController extends Controller
{
    public function __construct(
        private readonly ProfilePostService $posts,
        private readonly UserRepository $users,
        private readonly ReportService $reports,
        private readonly RateLimiter $limiter,
    ) {
    }

    #[Post('/members/{id:int}/profile-posts', name: 'member.profile_posts', middleware: [RequireMember::class])]
    public function create(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::ViewProfiles);
        $owner = $this->users->find($id) ?? $this->notFound();
        // A refusal leads back to the form on the profile, with what was written.
        $post = $this->posts->create($visitor, $owner, $request->string('message'));
        $this->flash($this->t('profile_posts.posted'));
        return $this->redirect($this->wallUrl($owner) . '#profile-post-' . $post->id);
    }

    /** Leads to the page of the profile the post is on. */
    #[Get('/profile-posts/{id:int}', name: 'profile-post')]
    public function show(Visitor $visitor, int $id): Response
    {
        [$post, $owner] = $this->load($visitor, $id);
        $page = $this->posts->pageOf($visitor, $post);
        return $this->redirect($this->wallUrl($owner, $page) . '#profile-post-' . $post->id);
    }

    #[Post('/profile-posts/{id:int}/delete', name: 'profile-post.delete', middleware: [RequireMember::class])]
    public function delete(Visitor $visitor, int $id): Response
    {
        [$post, $owner] = $this->load($visitor, $id);
        if (!$this->posts->canDelete($visitor, $post)) {
            throw new ForbiddenException();
        }
        $this->posts->delete($visitor, $post, $owner);
        $this->flash($this->t('profile_posts.deleted'));
        return $this->redirect($this->wallUrl($owner));
    }

    #[Post('/profile-posts/{id:int}/restore', name: 'profile-post.restore', middleware: [RequireMember::class])]
    public function restore(Visitor $visitor, int $id): Response
    {
        [$post, $owner] = $this->load($visitor, $id);
        if (!$this->posts->canRestore($visitor, $post)) {
            throw new ForbiddenException();
        }
        $this->posts->restore($visitor, $post, $owner);
        $this->flash($this->t('profile_posts.restored'));
        return $this->redirect($this->wallUrl($owner, $this->posts->pageOf($visitor, $post)) . '#profile-post-' . $post->id);
    }

    #[Get('/profile-posts/{id:int}/report', name: 'profile-post.report', middleware: [RequireMember::class])]
    public function reportForm(Visitor $visitor, int $id): Response
    {
        [$post, $owner] = $this->load($visitor, $id);
        if (!$this->posts->canReport($visitor, $post)) {
            throw new ForbiddenException();
        }
        return $this->render('members/report-profile-post', ['post' => $post, 'owner' => $owner]);
    }

    #[Post('/profile-posts/{id:int}/report', middleware: [RequireMember::class])]
    public function report(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $owner] = $this->load($visitor, $id);
        if (!$this->posts->canReport($visitor, $post)) {
            throw new ForbiddenException();
        }
        $input = $this->validate($request, ['reason' => Field::textarea()->required()->min(5)->max(2000)]);
        $wait = $this->limiter->hit(RateLimiter::bucket('report', (string) $visitor->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $this->reports->reportProfilePost($visitor, $post, $owner->username, $input->string('reason'));
        $this->flash($this->t('moderation.report_received'));
        return $this->redirectTo('profile-post', ['id' => $post->id]);
    }

    /**
     * A profile post the visitor may see, with the member whose profile it is on.
     *
     * @return array{0: ProfilePost, 1: User}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $post = $this->posts->find($id);
        $owner = $post !== null ? $this->users->find($post->profileUserId) : null;
        if ($post === null || $owner === null || ($owner->state !== UserState::Valid && !$visitor->can(Permission::AdminMembers))) {
            $this->notFound();
        }
        $visitor->authorize(Permission::ViewProfiles);
        if (!$post->isVisible() && !$this->posts->seesDeleted($visitor)) {
            $this->notFound();
        }
        return [$post, $owner];
    }

    private function wallUrl(User $owner, int $page = 1): string
    {
        return $this->url('member', ['id' => $owner->id, 'slug' => Str::slug($owner->username)], ['tab' => 'profile-posts', 'page' => $page > 1 ? $page : null]);
    }
}
