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
use Inferno\Moderation\ProfileCleanup;
use Inferno\Permission\Permission;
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
 * Reporting a member for their name, avatar, signature or profile, and
 * moderators removing what does not belong in a profile.
 */
final class MemberReportController extends Controller
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly ReportService $reports,
        private readonly ProfileCleanup $cleanup,
        private readonly RateLimiter $limiter,
    ) {
    }

    #[Get('/members/{id:int}/report', name: 'member.report', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        $member = $this->reportable($visitor, $id);
        return $this->render('members/report', ['member' => $member, 'subjects' => $this->reports->memberSubjects($visitor, $member)]);
    }

    #[Post('/members/{id:int}/report', middleware: [RequireMember::class])]
    public function report(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->reportable($visitor, $id);
        $input = $this->validate($request, [
            'subject' => Field::choice($this->reports->memberSubjects($visitor, $member))->required(),
            'reason' => Field::textarea()->required()->min(5)->max(2000),
        ]);
        $wait = $this->limiter->hit(RateLimiter::bucket('report', (string) $visitor->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $this->reports->reportMember($visitor, $member, $input->string('subject'), $input->string('reason'));
        $this->flash($this->t('moderation.report_received'));
        return $this->redirectTo('member', ['id' => $member->id, 'slug' => Str::slug($member->username)]);
    }

    #[Post('/mod/members/{id:int}/profile', name: 'mod.member.profile', middleware: [RequireMember::class])]
    public function removeFromProfile(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $part = $request->string('part');
        if (!ProfileCleanup::isPart($part)) {
            $this->notFound();
        }
        // Named before it goes: a custom field by its title.
        $label = $this->cleanup->label($part);
        $removed = $this->cleanup->remove($visitor, $member, $part);
        $this->flash($removed
            ? $this->t('members.profile_removed', ['name' => $member->username, 'part' => $label])
            : $this->t('members.profile_nothing'));
        return $this->safeRedirect($request->string('return'), $this->url('member', ['id' => $member->id, 'slug' => Str::slug($member->username)]));
    }

    /** A member the visitor may report: anyone active but themselves. */
    private function reportable(Visitor $visitor, int $id): User
    {
        $member = $this->users->find($id);
        if ($member === null || ($member->state !== UserState::Valid && !$visitor->can(Permission::AdminMembers))) {
            $this->notFound();
        }
        if ($member->id === $visitor->id || $member->state !== UserState::Valid || !$visitor->can(Permission::Report)) {
            throw new ForbiddenException($this->t('members.report_cannot'));
        }
        return $member;
    }
}
