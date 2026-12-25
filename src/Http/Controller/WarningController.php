<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\Str;
use Inferno\User\UserRepository;
use Inferno\Warning\PostingHolds;
use Inferno\Warning\WarningInput;
use Inferno\Warning\WarningRules;
use Inferno\Warning\WarningService;
use Inferno\Warning\WarningStep;

/**
 * Giving and withdrawing warnings and lifting the holds they led to
 * (moderators), and a member's own list.
 */
final class WarningController extends Controller
{
    public function __construct(
        private readonly WarningService $warnings,
        private readonly WarningRules $rules,
        private readonly PostingHolds $holds,
        private readonly UserRepository $users,
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/mod/warn/{id:int}', name: 'mod.warn', middleware: [RequireMember::class])]
    public function form(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        if (!$visitor->can(Permission::ModWarnMembers)) {
            throw new ForbiddenException();
        }
        [$postId, $title] = $this->content($visitor, $request->int('post'), $member->id);
        return $this->render('mod/warn', [
            'member' => $member,
            'refusal' => $this->warnings->refusal($visitor, $member),
            'postId' => $postId,
            'contentTitle' => $title,
            'history' => $this->warnings->forUser($member->id),
            'presets' => $this->rules->presets(),
            'steps' => $this->rules->steps(),
            'maxPoints' => WarningService::MAX_POINTS,
            'maxDays' => WarningRules::MAX_DAYS,
            'maxNote' => WarningRules::MAX_MESSAGE,
            'maxPublicNote' => WarningService::MAX_PUBLIC_NOTE,
        ]);
    }

    #[Post('/mod/warn/{id:int}', middleware: [RequireMember::class])]
    public function issue(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        [$postId, $title] = $this->content($visitor, $request->int('post'), $member->id);
        $choice = $request->string('preset');
        if ($choice === '' && mb_trim($request->string('reason')) === '' && $this->rules->presets() !== [] && $this->warnings->refusal($visitor, $member) === null) {
            throw new ValidationException(['preset' => $this->t('warnings.error_preset')]);
        }
        $outcome = $this->warnings->issue($visitor, $member, new WarningInput(
            presetId: ctype_digit($choice) ? (int) $choice : 0,
            reason: $request->string('reason'),
            points: $request->int('points'),
            days: $request->int('days'),
            memberMessage: $request->string('member_message'),
            staffNote: $request->string('staff_note'),
            publicNote: $request->string('public_note'),
        ), $postId, $title);

        $this->flash($outcome->steps === [] ? $this->t('warnings.issued', ['name' => $member->username]) : $this->t('warnings.issued_steps', [
            'name' => $member->username,
            'points' => $outcome->pointsAfter,
            'steps' => implode('; ', array_map(fn (WarningStep $step): string => $this->t($step->summaryKey(), ['days' => $step->days]), $outcome->steps)),
        ]));
        return $postId !== 0 ? $this->redirectTo('post', ['id' => $postId]) : $this->redirectTo('member', ['id' => $member->id, 'slug' => Str::slug($member->username)]);
    }

    #[Post('/mod/warnings/{id:int}/withdraw', name: 'mod.warnings.withdraw', middleware: [RequireMember::class])]
    public function withdraw(Request $request, Visitor $visitor, int $id): Response
    {
        $warning = $this->warnings->find($id) ?? $this->notFound();
        $this->warnings->withdraw($visitor, $warning);
        $this->flash($this->t('warnings.withdrawn'));
        return $this->safeRedirect($request->string('return'), $this->url('mod.warn', ['id' => $warning->userId]));
    }

    #[Post('/mod/members/{id:int}/hold/lift', name: 'mod.member.hold.lift', middleware: [RequireMember::class])]
    public function liftHold(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $lifted = $this->holds->lift($visitor, $member);
        $this->flash($this->t($lifted ? 'case_file.hold_lifted' : 'case_file.hold_none'));
        return $this->safeRedirect($request->string('return'), $this->url('mod.member', ['id' => $member->id]));
    }

    #[Get('/account/warnings', name: 'account.warnings', middleware: [RequireMember::class])]
    public function own(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $steps = $this->rules->steps();
        return $this->render('account/warnings', [
            'user' => $user,
            'section' => 'warnings',
            'warnings' => $this->warnings->forUser($user->id),
            'hold' => $this->holds->current($user),
            'steps' => $steps,
            // The points of the next step the member would reach.
            'nextPoints' => array_find($steps, static fn (WarningStep $step): bool => $step->points > $user->warningPoints)->points ?? 0,
        ]);
    }

    /**
     * The post a warning is about, if the visitor can see it and it belongs to the member.
     *
     * @return array{0: int, 1: string}
     */
    private function content(Visitor $visitor, int $postId, int $memberId): array
    {
        $post = $postId > 0 ? $this->posts->find($postId) : null;
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || $post->userId !== $memberId || !$this->policy->canViewPost($visitor, $post, $thread)) {
            return [0, ''];
        }
        return [$post->id, $thread->title];
    }
}
