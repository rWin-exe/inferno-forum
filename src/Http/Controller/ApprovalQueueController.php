<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostPresenter;
use Inferno\Forum\PostRepository;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\ApprovalQueue;
use Inferno\Moderation\AuthorNotices;
use Inferno\Moderation\BulkModeration;
use Inferno\Permission\Permission;
use Inferno\Poll\PollService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * New threads and replies that wait for approval: each with its whole
 * message, who wrote it and why it waits, so that a moderator can decide
 * without opening the thread. One entry or several at once.
 */
#[RouteGroup(prefix: '/mod/approvals', name: 'mod.approvals', middleware: [RequireMember::class])]
final class ApprovalQueueController extends Controller
{
    /** Messages with more text than this, or more pictures than the next, are folded. */
    private const int LONG_TEXT = 1_200;
    private const int MANY_PICTURES = 3;

    public function __construct(
        private readonly ApprovalQueue $queue,
        private readonly BulkModeration $bulk,
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly PostPresenter $presenter,
        private readonly AttachmentService $attachments,
        private readonly PollService $polls,
        private readonly TagService $tags,
        private readonly ForumPolicy $policy,
        private readonly ThreadFieldValues $fields,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $forums = $this->allowedForums($visitor);
        $counts = $this->queue->counts($visitor);
        $filter = in_array($request->string('filter'), ApprovalQueue::FILTERS, true) ? $request->string('filter') : ApprovalQueue::ALL;
        $forum = in_array($request->int('forum'), $forums, true) ? $request->int('forum') : 0;
        $pages = max(1, (int) ceil($counts->total($filter, $forum) / ApprovalQueue::PER_PAGE));
        // Deciding on the last entries of the last page leads to the one before it.
        $page = min($request->page(), $pages);

        $waiting = $counts->byForum();
        if ($forum !== 0) {
            // The chosen forum stays in the list once its last entry is decided.
            $waiting += [$forum => 0];
        }
        $titles = [];
        foreach ($this->nodes->tree()->flatten() as ['node' => $node]) {
            if (isset($waiting[$node->id])) {
                $titles[$node->id] = $node->title;
            }
        }
        $query = ['filter' => $filter === ApprovalQueue::ALL ? null : $filter, 'forum' => $forum === 0 ? null : $forum];
        return $this->render('mod/approvals', [
            'filter' => $filter,
            'filters' => array_combine(ApprovalQueue::FILTERS, array_map(static fn (string $f): int => $counts->total($f, $forum), ApprovalQueue::FILTERS)),
            'forum' => $forum,
            'forums' => $titles,
            'forumCounts' => $waiting,
            'total' => $counts->total(),
            'entries' => $this->entries($visitor, $this->queue->page($visitor, $filter, $forum, $page)),
            'page' => $page,
            'pages' => $pages,
            'query' => $query,
            'return' => $this->url('mod.approvals', [], [...$query, 'page' => $page > 1 ? $page : null]),
            'reasonMax' => AuthorNotices::REASON_MAX,
        ]);
    }

    /** Approves what was selected; several entries to reject are shown once more, with the reason to give. */
    #[Post('')]
    public function decide(Request $request, Visitor $visitor): Response
    {
        $this->allowedForums($visitor);
        $ids = $request->intList('ids');
        $action = $request->string('action');
        $return = $request->string('return');
        if ($ids === [] || !in_array($action, ['approve', 'reject'], true)) {
            $this->flash($this->t($ids === [] ? 'moderation.nothing_selected' : 'moderation.choose_action'), 'error');
            return $this->safeRedirect($return, $this->url('mod.approvals'));
        }
        if ($action === 'reject') {
            return $this->redirectTo('mod.approvals.reject', [], ['ids' => implode(',', array_slice($ids, 0, BulkModeration::MAX_ITEMS)), 'return' => $return]);
        }
        $this->report('approvals.approved', $this->bulk->decide($visitor, $ids, approve: true));
        return $this->safeRedirect($return, $this->url('mod.approvals'));
    }

    #[Get('/reject', name: '.reject')]
    public function confirmRejection(Request $request, Visitor $visitor): Response
    {
        $forums = $this->allowedForums($visitor);
        $entries = array_values(array_filter(
            $this->load(array_slice($request->intList('ids'), 0, BulkModeration::MAX_ITEMS)),
            static fn (array $entry): bool => $entry['waits'] && in_array($entry['thread']->nodeId, $forums, true),
        ));
        if ($entries === []) {
            // Someone else was faster, or the address is an old one.
            $this->flash($this->t('moderation.already_decided'), 'error');
            return $this->safeRedirect($request->string('return'), $this->url('mod.approvals'));
        }
        return $this->render('mod/approvals-reject', [
            'entries' => $entries,
            'return' => $this->safeReturn($request->string('return')) ?: $this->url('mod.approvals'),
            'reasonMax' => AuthorNotices::REASON_MAX,
            'canTell' => array_any($entries, static fn (array $entry): bool => $entry['post']->userId !== 0 && $entry['post']->userId !== $visitor->id),
        ]);
    }

    #[Post('/reject')]
    public function reject(Request $request, Visitor $visitor): Response
    {
        $this->allowedForums($visitor);
        $result = $this->bulk->decide(
            $visitor,
            $request->intList('ids'),
            approve: false,
            reason: mb_substr($request->string('reason'), 0, AuthorNotices::REASON_MAX),
            tellAuthors: $request->bool('tell_author'),
        );
        $this->report('approvals.rejected', $result);
        return $this->safeRedirect($request->string('return'), $this->url('mod.approvals'));
    }

    /**
     * The forums whose waiting content the visitor decides on; without any,
     * the queue is not for them.
     *
     * @return non-empty-list<int>
     */
    private function allowedForums(Visitor $visitor): array
    {
        $forums = $this->queue->forums($visitor);
        if ($forums === []) {
            throw new ForbiddenException();
        }
        return $forums;
    }

    /**
     * @param list<array{post: int, since: int, report: int}> $waiting
     * @return list<array<string, mixed>>
     */
    private function entries(Visitor $visitor, array $waiting): array
    {
        $loaded = [];
        foreach ($this->load(array_column($waiting, 'post')) as $entry) {
            $loaded[$entry['post']->id] = $entry;
        }
        $withFiles = array_keys(array_filter($loaded, static fn (array $e): bool => $e['post']->attachCount > 0));
        $files = $this->attachments->forContent('post', $withFiles);

        $entries = [];
        foreach ($waiting as $row) {
            // Decided or deleted between the two queries.
            if (!isset($loaded[$row['post']])) {
                continue;
            }
            ['post' => $post, 'thread' => $thread, 'isThread' => $isThread] = $loaded[$row['post']];
            $author = $post->author;
            // The same members the thread page offers these for: not the team, not oneself.
            $isOther = $author !== null && $author->id > 0 && $author->id !== $visitor->id && !$author->isStaff;
            $entries[] = [
                'post' => $post,
                'thread' => $thread,
                'isThread' => $isThread,
                'since' => $row['since'],
                'reportId' => $row['report'],
                'attachments' => $files[$post->id] ?? [],
                'poll' => $isThread && $thread->hasPoll ? $this->polls->find($thread->id) : null,
                'tags' => $isThread ? $this->tags->forThread($thread->id) : [],
                'facts' => $isThread ? $this->fields->of($thread) : [],
                'isLong' => mb_strlen(strip_tags($post->messageHtml)) > self::LONG_TEXT || substr_count($post->messageHtml, '<img') > self::MANY_PICTURES,
                'showIp' => $post->ip !== '' && $this->policy->canViewIps($visitor, $thread->nodeId),
                'canTell' => $post->userId !== 0 && $post->userId !== $visitor->id,
                'caseFile' => $isOther && ($visitor->can(Permission::ModWarnMembers) || $visitor->can(Permission::ModBanMembers)),
                'spam' => $isOther && $visitor->can(Permission::ModBanMembers),
            ];
        }
        return $entries;
    }

    /**
     * Posts with their authors and threads, in the order asked for.
     *
     * @param list<int> $postIds
     * @return list<array{post: ForumPost, thread: Thread, isThread: bool, waits: bool}>
     */
    private function load(array $postIds): array
    {
        $posts = [];
        foreach ($this->presenter->freshen($this->posts->findManyWithAuthor($postIds)) as $post) {
            $posts[$post->id] = $post;
        }
        $threads = [];
        foreach ($this->threads->findMany(array_values(array_unique(array_map(static fn (ForumPost $p): int => $p->threadId, $posts)))) as $thread) {
            $threads[$thread->id] = $thread;
        }
        $entries = [];
        foreach ($postIds as $id) {
            $post = $posts[$id] ?? null;
            $thread = $post !== null ? $threads[$post->threadId] ?? null : null;
            if ($post === null || $thread === null) {
                continue;
            }
            $isThread = $post->isFirstPost($thread);
            $entries[] = [
                'post' => $post,
                'thread' => $thread,
                'isThread' => $isThread,
                'waits' => $isThread ? $thread->state->value === 'moderated' : $post->state->value === 'moderated' && $thread->isVisible(),
            ];
        }
        return $entries;
    }

    /**
     * @param array{done: int, skipped: int} $result
     */
    private function report(string $key, array $result): void
    {
        $this->flash($this->t($key, $result), $result['done'] > 0 ? 'success' : 'error');
    }
}
