<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Contact\ContactService;
use Inferno\Conversation\ConversationService;
use Inferno\Conversation\Message;
use Inferno\Forum\PostRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\ApprovalQueue;
use Inferno\Moderation\CaseFile;
use Inferno\Moderation\MemberAddresses;
use Inferno\Moderation\ModerationLog;
use Inferno\Moderation\ProfileCleanup;
use Inferno\Moderation\RegistrationBlocks;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Moderation\SpamCleaner;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfileField;
use Inferno\Profile\ProfileFieldService;
use Inferno\Profile\ProfilePost;
use Inferno\Profile\ProfilePostService;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\User\AvatarService;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;
use Inferno\Validation\Field;

#[RouteGroup(prefix: '/mod', name: 'mod.', middleware: [RequireMember::class])]
final class ModerationController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ModerationLog $log,
        private readonly PostRepository $posts,
        private readonly UserRepository $users,
        private readonly ConversationService $conversations,
        private readonly SpamCleaner $spam,
        private readonly CaseFile $caseFile,
        private readonly ProfilePostService $profilePosts,
        private readonly RegistrationQueue $registrations,
        private readonly Settings $settings,
        private readonly RegistrationBlocks $blocks,
        private readonly MemberAddresses $addresses,
        private readonly ProfileCleanup $cleanup,
        private readonly AvatarService $avatars,
        private readonly ProfileFieldService $fields,
        private readonly ContactService $contact,
        private readonly \Inferno\Moderation\ReportHolds $holds,
        private readonly ApprovalQueue $approvals,
    ) {
    }

    #[Get('/spam/{id:int}', name: 'spam')]
    public function spamForm(Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $refusal = $this->spam->refusal($visitor, $member);
        if ($refusal !== null && !$visitor->can(Permission::ModBanMembers)) {
            throw new ForbiddenException();
        }
        $preview = $this->spam->preview($member);
        $showIps = $this->addresses->canView($visitor);
        return $this->render('mod/spam', [
            'member' => $member,
            'refusal' => $refusal,
            'preview' => $preview,
            'showIps' => $showIps,
            // Accounts nobody knows yet on the same addresses: perhaps the same person's, to look at next.
            'newcomers' => $showIps ? array_filter(
                $this->addresses->sharedWith($member->id, [...$preview['addresses']['block'], ...$preview['addresses']['shared']]),
                static fn (array $account): bool => !$account['banned'] && !$account['established'],
            ) : [],
            'blockDays' => min(RegistrationBlocks::DEFAULT_DAYS, $this->blocks->maxDays()),
            'maxBlockDays' => $this->blocks->maxDays(),
        ]);
    }

    #[Post('/spam/{id:int}')]
    public function spamClean(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->users->find($id) ?? $this->notFound();
        $result = $this->spam->clean(
            $visitor,
            $member,
            ban: $request->bool('ban'),
            removeContent: $request->bool('remove_content'),
            clearProfile: $request->bool('clear_profile'),
            blockDomain: $request->bool('block_domain'),
            removeConversations: $request->bool('remove_conversations'),
            blockDays: $request->bool('block_addresses') ? max(1, $request->int('block_days')) : 0,
        );
        $this->flash($this->t('spam.done', [
            'threads' => $result['threads'],
            'posts' => $result['posts'],
            'profile_posts' => $result['profile_posts'],
            'votes' => $result['votes'],
            'conversations' => $result['conversations'],
            'addresses' => $result['addresses'],
            'skipped' => $result['skipped'],
        ]));
        return $this->redirectTo('member', ['id' => $member->id, 'slug' => Str::slug($member->username)]);
    }

    #[Get('', name: 'dashboard')]
    public function dashboard(Visitor $visitor): Response
    {
        $this->assertModerator($visitor);
        $reports = $this->reports->list($visitor, 'open', 20);
        return $this->render('mod/dashboard', [
            'reports' => $reports,
            'openReports' => $this->reports->count($visitor, 'open'),
            'myReports' => $this->reports->count($visitor, 'mine'),
            'assignees' => $this->assignees($reports),
            'canReports' => $visitor->can(Permission::ModHandleReports),
            // For those who approve somewhere.
            'approvals' => $this->approvals->forums($visitor) !== [] ? $this->approvals->counts($visitor) : null,
            'logEntries' => $visitor->can(Permission::ModViewLog) ? $this->log->recent(15) : [],
            'waitingRegistrations' => $this->waitingRegistrations($visitor),
            'openContact' => $visitor->can(Permission::ModHandleContact) ? $this->contact->count($visitor, 'open') : null,
        ]);
    }

    /** How many registrations wait, for those who decide on them, while the board approves members or some still wait. */
    private function waitingRegistrations(Visitor $visitor): ?int
    {
        if (!$visitor->can(Permission::ModApproveRegistrations)) {
            return null;
        }
        $count = $this->registrations->count();
        return $count > 0 || $this->settings->bool(Setting::ApproveRegistrations) ? $count : null;
    }

    #[Get('/reports', name: 'reports')]
    public function reports(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModHandleReports);
        $filter = in_array($request->string('filter'), ReportService::FILTERS, true) ? $request->string('filter') : 'open';
        $page = $request->page();
        $reports = $this->reports->list($visitor, $filter, 30, ($page - 1) * 30);
        return $this->render('mod/reports', [
            'filter' => $filter,
            'filters' => ReportService::FILTERS,
            'counts' => ['open' => $this->reports->count($visitor, 'open'), 'mine' => $this->reports->count($visitor, 'mine'), 'unassigned' => $this->reports->count($visitor, 'unassigned')],
            'reports' => $reports,
            'assignees' => $this->assignees($reports),
            'page' => $page,
            'pages' => max(1, (int) ceil($this->reports->count($visitor, $filter) / 30)),
        ]);
    }

    #[Get('/reports/{id:int}', name: 'report')]
    public function report(Visitor $visitor, int $id): Response
    {
        $report = $this->visibleReport($visitor, $id);
        // Reported content may have been deleted since; show what is still there.
        $content = match ($report['content_type']) {
            'post' => $this->posts->findWithAuthor((int) $report['content_id']),
            // Staff see only the reported message, never the rest of the private conversation.
            ConversationService::CONTENT_TYPE => $this->conversations->findMessage((int) $report['content_id']),
            'profile_post' => $this->profilePosts->find((int) $report['content_id']),
            // A member reported for their name, avatar, signature or profile: as they are now.
            'user' => $this->users->find((int) $report['content_id']),
            default => null,
        };
        $contentUrl = match (true) {
            $content instanceof \Inferno\Forum\Post => $this->url('post', ['id' => $content->id]),
            $content instanceof ProfilePost => $this->url('profile-post', ['id' => $content->id]),
            $content instanceof User => $this->url('member', ['id' => $content->id, 'slug' => Str::slug($content->username)]),
            default => null,
        };
        $reported = (int) $report['content_user_id'] > 0 ? $this->users->find((int) $report['content_user_id']) : null;
        $assigneeId = (int) $report['assigned_user_id'];
        $comments = array_map(static function (array $comment): array {
            // What a member report was about, as it was when it was made.
            $snapshot = is_string($comment['snapshot'] ?? null) ? json_decode($comment['snapshot'], true) : null;
            return ['snapshot' => is_array($snapshot) ? $snapshot : []] + $comment;
        }, $this->reports->comments($id));
        $snapshotted = array_any($comments, static fn (array $comment): bool => isset($comment['snapshot']['avatar']));
        return $this->render('mod/report', [
            'report' => $report,
            'comments' => $comments,
            'avatarNow' => $content instanceof User && $snapshotted ? $this->avatars->fingerprint($content) : null,
            // The member's custom profile fields: those the moderator may read now, and all of them for what was reported.
            'profileFields' => $content instanceof User ? $this->fields->visibleValues($visitor, $content->id) : [],
            'fieldTitles' => $content instanceof User ? array_column(array_map(static fn (ProfileField $field): array => [$field->id, $field->title], $this->fields->all()), 1, 0) : [],
            'fieldValues' => $content instanceof User ? $this->fields->valuesOf($content->id) : [],
            'cleanupParts' => $content instanceof User && $this->cleanup->refusal($visitor, $content) === null ? $this->cleanup->filled($content) : null,
            'content' => $content,
            'contentUrl' => $contentUrl,
            'isPrivate' => $content instanceof Message || $report['content_type'] === ConversationService::CONTENT_TYPE,
            'files' => $content instanceof Message ? $this->conversations->files([$content])[$content->id] ?? [] : [],
            'author' => new UserSummary((int) $report['content_user_id'], (string) $report['content_username']),
            'caseFileUrl' => $reported !== null && $this->caseFile->canOpen($visitor, $reported) ? $this->url('mod.member', ['id' => $reported->id]) : null,
            'assignee' => $assigneeId === 0 ? null : ($this->users->summaries([$assigneeId])[$assigneeId] ?? null),
            'handlers' => $this->reports->handlers($report),
        ]);
    }

    #[Post('/reports/{id:int}', name: 'report.update')]
    public function updateReport(Request $request, Visitor $visitor, int $id): Response
    {
        $this->visibleReport($visitor, $id);
        $input = $this->validate($request, [
            'state' => Field::choice(['open', 'resolved', 'rejected'])->required(),
            'comment' => Field::textarea()->max(2000),
        ]);
        $this->reports->resolve($visitor, $id, $input->string('state'), $input->string('comment'));
        $this->holds->afterDecision($visitor, $id, $input->string('state'));
        $this->flash($this->t('moderation.report_updated'));
        return $input->string('state') === 'open' ? $this->redirectTo('mod.report', ['id' => $id]) : $this->redirectTo('mod.reports');
    }

    #[Post('/reports/{id:int}/assign', name: 'report.assign')]
    public function assignReport(Request $request, Visitor $visitor, int $id): Response
    {
        $report = $this->visibleReport($visitor, $id);
        $assignee = $request->string('assignee') === 'me' ? $visitor->id : $request->int('assignee');
        $current = (int) $report['assigned_user_id'];
        // Closed reports keep whoever handled them.
        if ($report['state'] !== 'open' || $assignee === $current) {
            return $this->redirectTo('mod.report', ['id' => $id]);
        }
        // Someone else took or handed on the report since the page was shown: say so, change nothing.
        $from = $request->string('from') === '' ? $current : $request->int('from');
        if ($from !== $current || !$this->reports->assign($visitor, $report, $assignee)) {
            $this->flash($this->t('moderation.assignment_changed'), 'error');
            return $this->redirectTo('mod.report', ['id' => $id]);
        }
        $this->flash($this->t(match (true) {
            $assignee === 0 => 'moderation.report_unassigned',
            $assignee === $visitor->id => 'moderation.report_taken',
            default => 'moderation.report_assigned',
        }));
        return $this->redirectTo('mod.report', ['id' => $id]);
    }

    /**
     * @return array<string, scalar|null>
     */
    private function visibleReport(Visitor $visitor, int $id): array
    {
        $visitor->authorize(Permission::ModHandleReports);
        $report = $this->reports->find($id) ?? $this->notFound();
        // Reports from a forum the moderator cannot read are for those who can.
        if (!$this->reports->canSee($visitor, $report)) {
            $this->notFound();
        }
        return $report;
    }

    /**
     * The moderators the listed reports are handed to.
     *
     * @param list<array<string, scalar|null>> $reports
     * @return array<int, UserSummary>
     */
    private function assignees(array $reports): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $report): int => (int) $report['assigned_user_id'], $reports))));
        return $ids === [] ? [] : $this->users->summaries($ids);
    }

    #[Get('/log', name: 'log')]
    public function log(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModViewLog);
        $page = $request->page();
        return $this->render('mod/log', [
            'entries' => $this->log->recent(50, ($page - 1) * 50),
            'page' => $page,
            'pages' => max(1, (int) ceil($this->log->count() / 50)),
        ]);
    }

    private function assertModerator(Visitor $visitor): void
    {
        if (!$visitor->isModerator()) {
            throw new ForbiddenException();
        }
    }
}
