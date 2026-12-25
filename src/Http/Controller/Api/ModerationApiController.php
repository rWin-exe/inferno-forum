<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Api;

use Inferno\Alert\AlertType;
use Inferno\Api\ApiContent;
use Inferno\Api\ApiGuard;
use Inferno\Api\ApiKey;
use Inferno\Api\ApiPresenter;
use Inferno\Api\ApiScope;
use Inferno\Api\ThreadUpdate;
use Inferno\Auth\Visitor;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostingService;
use Inferno\Forum\Thread;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ConflictException;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ApprovalQueue;
use Inferno\Moderation\AuthorNotices;
use Inferno\Moderation\BanService;
use Inferno\Moderation\CaseFile;
use Inferno\Moderation\HoldReason;
use Inferno\Moderation\ModerationLog;
use Inferno\Moderation\ModerationService;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Moderation\ReportHolds;
use Inferno\Permission\Permission;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\Route;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\Validation\Field;
use Inferno\Validation\Validator;
use Inferno\View\Runtime;
use Inferno\Warning\Warning;
use Inferno\Warning\WarningInput;
use Inferno\Warning\WarningPreset;
use Inferno\Warning\WarningRules;
use Inferno\Warning\WarningService;
use Inferno\Warning\WarningStep;
use Time\Duration;

/**
 * Changing and removing content, approvals, reports, warnings and bans over
 * the REST API (see docs/API.md). What members do to their own posts and
 * threads takes the "write" scope; everything else takes "moderate", and the
 * rights the member has as a moderator on the website.
 */
#[RouteGroup(prefix: '/api/v1', name: 'api.v1')]
final class ModerationApiController extends Controller
{
    /** The longest ban with an end, in days. */
    private const int MAX_BAN_DAYS = 3650;

    public function __construct(
        private readonly ApiGuard $guard,
        private readonly ApiContent $content,
        private readonly ThreadUpdate $update,
        private readonly ForumPolicy $policy,
        private readonly PostingService $posting,
        private readonly ModerationService $moderation,
        private readonly AuthorNotices $notices,
        private readonly ApprovalQueue $queue,
        private readonly ReportService $reports,
        private readonly ReportHolds $holds,
        private readonly ModerationLog $log,
        private readonly WarningService $warnings,
        private readonly WarningRules $warningRules,
        private readonly BanService $bans,
        private readonly CaseFile $caseFile,
        private readonly RegistrationQueue $registrations,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    /** Changes whatever the request names; everything else stays as it is. */
    #[Route('/threads/{id:int}', methods: ['PATCH'], name: '.thread.update', csrf: false)]
    public function updateThread(Request $request, Visitor $visitor, int $id): Response
    {
        $key = $this->guard->require($request, $visitor, ApiScope::Write, ApiScope::Moderate);
        $thread = $this->content->thread($visitor, $id);
        if ($thread->userId !== $visitor->id || !ThreadUpdate::onlyContent($request->body)) {
            $this->guard->requireScope($key, ApiScope::Moderate);
        }
        $changed = $this->update->apply($visitor, $thread, $request->body);
        // Moved where the member may move threads to, it can always be shown.
        return $this->json(['data' => $this->content->showThread($visitor, $changed)]);
    }

    #[Route('/threads/{id:int}', methods: ['DELETE'], name: '.thread.delete', csrf: false)]
    public function deleteThread(Request $request, Visitor $visitor, int $id): Response
    {
        $key = $this->guard->require($request, $visitor, ApiScope::Write, ApiScope::Moderate);
        $thread = $this->content->thread($visitor, $id);
        [$first] = $this->content->post($visitor, $thread->firstPostId);
        return $this->remove($request, $visitor, $key, $first, $thread);
    }

    #[Post('/threads/{id:int}/restore', name: '.thread.restore', csrf: false)]
    public function restoreThread(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $this->restore($visitor, null, $this->content->thread($visitor, $id));
        return $this->json(['data' => $this->content->showThread($visitor, $this->content->thread($visitor, $id))]);
    }

    #[Route('/posts/{id:int}', methods: ['PATCH'], name: '.post.update', csrf: false)]
    public function updatePost(Request $request, Visitor $visitor, int $id): Response
    {
        $key = $this->guard->require($request, $visitor, ApiScope::Write, ApiScope::Moderate);
        [$post, $thread] = $this->content->post($visitor, $id);
        if ($post->userId !== $visitor->id) {
            $this->guard->requireScope($key, ApiScope::Moderate);
        }
        $input = $this->validate($request, ['message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength))]);
        return $this->json(['data' => $this->content->showPost($visitor, $this->posting->edit($visitor, $post, $thread, $input->string('message')))]);
    }

    /** Deletes a post; the first one takes its thread along. */
    #[Route('/posts/{id:int}', methods: ['DELETE'], name: '.post.delete', csrf: false)]
    public function deletePost(Request $request, Visitor $visitor, int $id): Response
    {
        $key = $this->guard->require($request, $visitor, ApiScope::Write, ApiScope::Moderate);
        [$post, $thread] = $this->content->post($visitor, $id);
        return $this->remove($request, $visitor, $key, $post, $thread);
    }

    #[Post('/posts/{id:int}/restore', name: '.post.restore', csrf: false)]
    public function restorePost(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        [$post, $thread] = $this->content->post($visitor, $id);
        $this->restore($visitor, $post, $thread);
        return $this->json(['data' => $this->content->showPost($visitor, $post)]);
    }

    /** Approves a waiting reply, or by its first post a waiting thread. */
    #[Post('/posts/{id:int}/approve', name: '.post.approve', csrf: false)]
    public function approve(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        [$post, $thread] = $this->waiting($visitor, $id);
        if ($post->isFirstPost($thread)) {
            $this->moderation->approveThread($visitor, $thread);
        } else {
            $this->moderation->approvePost($visitor, $post, $thread);
        }
        return $this->json(['data' => $this->content->showPost($visitor, $post)]);
    }

    /** Refuses a waiting reply or thread: it is deleted, and can be restored. */
    #[Post('/posts/{id:int}/reject', name: '.post.reject', csrf: false)]
    public function reject(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        [$post, $thread] = $this->waiting($visitor, $id);
        $input = $this->removalInput($request);
        $this->moderation->reject($visitor, $post, $thread, $input['reason']);
        if ($input['tell']) {
            $this->notices->removed($visitor, AlertType::ContentRejected, [[$thread, $post]], $input['reason']);
        }
        return ApiPresenter::nothing();
    }

    /** Reports a post to the board's team. */
    #[Post('/posts/{id:int}/report', name: '.post.report', csrf: false)]
    public function reportPost(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Write);
        [$post, $thread] = $this->content->post($visitor, $id);
        if (!$this->policy->canReport($visitor, $post->userId)) {
            throw new ForbiddenException();
        }
        $input = $this->validate($request, ['reason' => Field::textarea()->required()->min(5)->max(2000)]);
        // The same limit as on the website, and shared with it.
        $wait = $this->limiter->hit(RateLimiter::bucket('report', (string) $visitor->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $this->holds->afterReport($this->reports->reportPost($visitor, $post, $thread, $input->string('reason')));
        return ApiPresenter::nothing();
    }

    /** What waits for approval in the forums the member approves in, the oldest first. */
    #[Get('/moderation/approvals', name: '.moderation.approvals')]
    public function approvals(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $forums = $this->queue->forums($visitor);
        if ($forums === []) {
            throw new ForbiddenException();
        }
        $input = Validator::validate($request->query, [
            'filter' => Field::choice(ApprovalQueue::FILTERS)->default(ApprovalQueue::ALL),
            'forum_id' => Field::int()->min(0)->default(0),
        ]);
        $forumId = $input->int('forum_id');
        if ($forumId !== 0 && !in_array($forumId, $forums, true)) {
            throw new ValidationException(['forum_id' => $this->t('api.forum_unknown')]);
        }
        [$page, $perPage] = ApiPresenter::paging($request, ApprovalQueue::PER_PAGE);
        $data = [];
        foreach ($this->queue->page($visitor, $input->string('filter'), $forumId, $page, $perPage) as $entry) {
            try {
                [$post, $thread] = $this->content->post($visitor, $entry['post']);
            } catch (NotFoundException) {
                // Decided on and removed since the list was read.
                continue;
            }
            $data[] = ApiPresenter::waiting(
                $this->content->showThread($visitor, $thread),
                $this->content->showPost($visitor, $post),
                $post->isFirstPost($thread),
                $entry['since'],
                $entry['report'],
                HoldReason::explain($post->holdReason, Runtime::translator()) ?? '',
            );
        }
        return $this->json(['data' => $data, 'meta' => ApiPresenter::meta($page, $perPage, $this->queue->counts($visitor)->total($input->string('filter'), $forumId))]);
    }

    #[Get('/moderation/reports', name: '.moderation.reports')]
    public function reports(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModHandleReports);
        $filter = Validator::validate($request->query, ['filter' => Field::choice(ReportService::FILTERS)->default('open')])->string('filter');
        [$page, $perPage] = ApiPresenter::paging($request, 30);
        return $this->json([
            'data' => array_map(ApiPresenter::report(...), $this->reports->list($visitor, $filter, $perPage, ($page - 1) * $perPage)),
            'meta' => ApiPresenter::meta($page, $perPage, $this->reports->count($visitor, $filter)),
        ]);
    }

    #[Get('/moderation/reports/{id:int}', name: '.moderation.report')]
    public function report(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        return $this->json(['data' => $this->showReport($this->visibleReport($visitor, $id))]);
    }

    /** Closes a report or opens it again ("state", "comment"), and hands it to a moderator ("assigned_to"). */
    #[Route('/moderation/reports/{id:int}', methods: ['PATCH'], name: '.moderation.report.update', csrf: false)]
    public function updateReport(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $report = $this->visibleReport($visitor, $id);
        $input = $this->validate($request, [
            'state' => Field::choice(['open', 'resolved', 'rejected']),
            'comment' => Field::textarea()->max(2000),
            'assigned_to' => Field::int()->min(0),
        ]);
        $assign = array_key_exists('assigned_to', $request->body);
        if (!$assign && $input->string('state') === '') {
            throw new ValidationException(['state' => $this->t('api.nothing_to_change')]);
        }
        if ($assign) {
            $assignee = $input->intOrNull('assigned_to') ?? 0;
            // Closed reports keep whoever handled them.
            if ($report['state'] !== 'open' && $assignee !== (int) $report['assigned_user_id']) {
                throw new ConflictException($this->t('api.report_closed'));
            }
            try {
                if (!$this->reports->assign($visitor, $report, $assignee) && $assignee !== (int) $report['assigned_user_id']) {
                    throw new ConflictException($this->t('moderation.assignment_changed'));
                }
            } catch (ValidationException $e) {
                throw new ValidationException(['assigned_to' => array_first($e->errors) ?? '']);
            }
        }
        if ($input->string('state') !== '') {
            $this->reports->resolve($visitor, $id, $input->string('state'), $input->string('comment'));
            $this->holds->afterDecision($visitor, $id, $input->string('state'));
        }
        return $this->json(['data' => $this->showReport($this->visibleReport($visitor, $id))]);
    }

    #[Get('/moderation/log', name: '.moderation.log')]
    public function log(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModViewLog);
        [$page, $perPage] = ApiPresenter::paging($request, 50);
        return $this->json([
            'data' => array_map(ApiPresenter::logEntry(...), $this->log->recent($perPage, ($page - 1) * $perPage)),
            'meta' => ApiPresenter::meta($page, $perPage, $this->log->count()),
        ]);
    }

    /** Accounts that wait for approval, the oldest first. */
    #[Get('/moderation/registrations', name: '.moderation.registrations')]
    public function registrations(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModApproveRegistrations);
        return $this->json([
            'data' => array_map(ApiPresenter::registration(...), $this->registrations->pending($visitor)),
            'meta' => ['total' => $this->registrations->count()],
        ]);
    }

    #[Post('/moderation/registrations/{id:int}/approve', name: '.moderation.registration.approve', csrf: false)]
    public function approveRegistration(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModApproveRegistrations);
        $member = $this->registrations->approve($visitor, $id) ?? throw new ConflictException($this->t('moderation.already_decided'));
        return $this->json(['data' => ApiPresenter::member($member)]);
    }

    /** Turns a registration down: the account is deleted, and the applicant gets the reason by e-mail. */
    #[Post('/moderation/registrations/{id:int}/reject', name: '.moderation.registration.reject', csrf: false)]
    public function rejectRegistration(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModApproveRegistrations);
        $input = $this->validate($request, ['reason' => Field::text()->max(RegistrationQueue::REASON_MAX)]);
        if ($this->registrations->reject($visitor, $id, $input->string('reason')) === null) {
            throw new ConflictException($this->t('moderation.already_decided'));
        }
        return ApiPresenter::nothing();
    }

    /** The reasons for warnings the team prepared. */
    #[Get('/moderation/warning-reasons', name: '.moderation.warning-reasons')]
    public function warningReasons(Request $request, Visitor $visitor): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModWarnMembers);
        return $this->json(['data' => array_map(static fn (WarningPreset $p): array => ApiPresenter::warningReason($p), $this->warningRules->presets())]);
    }

    #[Get('/members/{id:int}/warnings', name: '.member.warnings')]
    public function memberWarnings(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModWarnMembers);
        $member = $this->member($visitor, $id);
        $now = $this->clock->timestamp();
        return $this->json([
            'data' => array_map(static fn (Warning $w): array => ApiPresenter::warning($w, $now), $this->warnings->forUser($member->id)),
            'meta' => ['points' => $this->warnings->activePoints($member->id)],
        ]);
    }

    /** Warns a member, for a prepared reason ("reason_id") or one of the moderator's own. */
    #[Post('/members/{id:int}/warnings', name: '.member.warn', csrf: false)]
    public function warn(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $member = $this->users->find($id) ?? $this->notFound();
        $input = $this->validate($request, [
            'reason_id' => Field::int()->min(0)->default(0),
            'reason' => Field::text()->max(WarningRules::MAX_TITLE),
            'points' => Field::int()->min(0)->max(WarningService::MAX_POINTS)->default(0),
            'days' => Field::int()->min(0)->max(WarningRules::MAX_DAYS)->default(0),
            'member_message' => Field::textarea()->max(WarningRules::MAX_MESSAGE),
            'staff_note' => Field::textarea()->max(WarningRules::MAX_MESSAGE),
            'public_note' => Field::text()->max(WarningService::MAX_PUBLIC_NOTE),
            'post_id' => Field::int()->min(0)->default(0),
        ]);
        $title = '';
        if ($input->int('post_id') !== 0) {
            try {
                [$post, $thread] = $this->content->post($visitor, $input->int('post_id'));
            } catch (NotFoundException) {
                $post = null;
            }
            if ($post === null || $post->userId !== $member->id) {
                throw new ValidationException(['post_id' => $this->t('api.post_not_by_member')]);
            }
            $title = $thread->title;
        }
        try {
            $outcome = $this->warnings->issue($visitor, $member, new WarningInput(
                presetId: $input->int('reason_id'),
                reason: $input->string('reason'),
                points: $input->int('points'),
                days: $input->int('days'),
                memberMessage: $input->string('member_message'),
                staffNote: $input->string('staff_note'),
                publicNote: $input->string('public_note'),
            ), $input->int('post_id'), $title);
        } catch (ValidationException $e) {
            throw isset($e->errors['preset']) ? new ValidationException(['reason_id' => $e->errors['preset']]) : $e;
        }
        $warning = $this->warnings->find($outcome->warningId) ?? $this->notFound();
        return $this->json([
            'data' => ApiPresenter::warning($warning, $this->clock->timestamp()),
            'meta' => [
                'points' => $outcome->pointsAfter,
                // What the member's points led to, such as a ban.
                'consequences' => array_map(static fn (WarningStep $step): array => ['points' => $step->points, 'action' => $step->action, 'duration' => $step->duration, 'days' => $step->duration === 'days' ? $step->days : null], $outcome->steps),
            ],
        ], 201);
    }

    /** Takes a warning back; it stays on record as withdrawn. */
    #[Post('/warnings/{id:int}/withdraw', name: '.warning.withdraw', csrf: false)]
    public function withdrawWarning(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModWarnMembers);
        $warning = $this->warnings->find($id) ?? $this->notFound();
        if (!$this->warnings->withdraw($visitor, $warning)) {
            throw new ConflictException($this->t('api.warning_withdrawn'));
        }
        return $this->json(['data' => ApiPresenter::warning($this->warnings->find($warning->id) ?? $warning, $this->clock->timestamp())]);
    }

    /** The member's ban, or null. */
    #[Get('/members/{id:int}/ban', name: '.member.ban')]
    public function memberBan(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $visitor->authorize(Permission::ModBanMembers);
        $member = $this->member($visitor, $id);
        $ban = $this->bans->current($member->id);
        return $this->json(['data' => $ban === null ? null : ApiPresenter::ban($member->id, $ban)]);
    }

    /** Bans the member, or changes the ban they have. */
    #[Route('/members/{id:int}/ban', methods: ['PUT'], name: '.member.ban.set', csrf: false)]
    public function banMember(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $member = $this->bannable($visitor, $id);
        $input = $this->validate($request, [
            'days' => Field::int()->required()->min(0)->max(self::MAX_BAN_DAYS),
            'reason' => Field::text()->required()->max(255),
        ]);
        $this->bans->ban($visitor, $member, $input->int('days'), $input->string('reason'));
        return $this->json(['data' => ApiPresenter::ban($member->id, $this->bans->current($member->id) ?? $this->notFound())]);
    }

    /** Lifts the member's ban, if there is one. */
    #[Route('/members/{id:int}/ban', methods: ['DELETE'], name: '.member.ban.lift', csrf: false)]
    public function liftBan(Request $request, Visitor $visitor, int $id): Response
    {
        $this->guard->require($request, $visitor, ApiScope::Moderate);
        $this->bans->lift($visitor, $this->bannable($visitor, $id));
        return ApiPresenter::nothing();
    }

    private function remove(Request $request, Visitor $visitor, ApiKey $key, ForumPost $post, Thread $thread): Response
    {
        $permanent = $request->bool('permanent');
        if ($permanent || $post->userId !== $visitor->id) {
            $this->guard->requireScope($key, ApiScope::Moderate);
        }
        $input = $this->removalInput($request);
        $wasDeleted = ($post->isFirstPost($thread) ? $thread->state : $post->state) === ContentState::Deleted;
        if ($wasDeleted && !$permanent) {
            throw new ConflictException($this->t('api.already_deleted'));
        }
        $this->moderation->deletePost($visitor, $post, $thread, $permanent, $input['reason']);
        if ($input['tell'] && !$wasDeleted) {
            $this->notices->removed($visitor, AlertType::ContentDeleted, [[$thread, $post]], $input['reason']);
        }
        return ApiPresenter::nothing();
    }

    /**
     * @return array{reason: string, tell: bool} why something is removed, and whether its author hears of it
     */
    private function removalInput(Request $request): array
    {
        // DELETE requests may carry these in the query as well as in the body.
        $input = Validator::validate($request->body + $request->query, ['reason' => Field::text()->max(AuthorNotices::REASON_MAX), 'tell_author' => Field::bool()]);
        return ['reason' => $input->string('reason'), 'tell' => $input->bool('tell_author')];
    }

    /** @param ForumPost|null $post null for the thread itself, as is its first post */
    private function restore(Visitor $visitor, ?ForumPost $post, Thread $thread): void
    {
        $isThread = $post === null || ($post->isFirstPost($thread) && $post->state !== ContentState::Deleted);
        if (($isThread ? $thread->state : $post->state) !== ContentState::Deleted) {
            throw new ConflictException($this->t('api.not_deleted'));
        }
        if ($isThread) {
            $this->moderation->restoreThread($visitor, $thread);
        } else {
            $this->moderation->restorePost($visitor, $post, $thread);
        }
    }

    /**
     * @return array{0: ForumPost, 1: Thread}
     */
    private function waiting(Visitor $visitor, int $id): array
    {
        [$post, $thread] = $this->content->post($visitor, $id);
        if (!$this->policy->canApprove($visitor, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        if (($post->isFirstPost($thread) ? $thread->state : $post->state) !== ContentState::Moderated) {
            throw new ConflictException($this->t('moderation.already_decided'));
        }
        return [$post, $thread];
    }

    /** A member whose case the visitor may look into. */
    private function member(Visitor $visitor, int $id): User
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $refusal = $this->caseFile->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        return $member;
    }

    private function bannable(Visitor $visitor, int $id): User
    {
        $visitor->authorize(Permission::ModBanMembers);
        $member = $this->member($visitor, $id);
        $refusal = $this->bans->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        return $member;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function visibleReport(Visitor $visitor, int $id): array
    {
        $visitor->authorize(Permission::ModHandleReports);
        $report = $this->reports->find($id);
        if ($report === null || !$this->reports->canSee($visitor, $report)) {
            $this->notFound();
        }
        return $report;
    }

    /**
     * @param array<string, scalar|null> $report
     * @return array<string, mixed>
     */
    private function showReport(array $report): array
    {
        return ApiPresenter::report($report) + ['comments' => array_map(ApiPresenter::reportComment(...), $this->reports->comments((int) $report['id']))];
    }
}
