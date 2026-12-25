<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\AlertService;
use Inferno\Attachment\EditorFiles;
use Inferno\Auth\Landing;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Formatter\Formatter;
use Inferno\Formatter\PlainText;
use Inferno\Forum\Articles;
use Inferno\Forum\ContentState;
use Inferno\Forum\DraftService;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\ForumRules;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostPresenter;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PublicContent;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\ScheduledThreads;
use Inferno\Forum\StructuredData;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\Tag;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadEventPresenter;
use Inferno\Forum\ThreadEvents;
use Inferno\Forum\ThreadHighlights;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadType;
use Inferno\Forum\WatchService;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Application;
use Inferno\Moderation\ModerationService;
use Inferno\Moderation\ReplyBans;
use Inferno\Moderation\ThreadSchedules;
use Inferno\Permission\Permission;
use Inferno\Poll\PollForm;
use Inferno\Poll\PollService;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Search\SimilarThreads;
use Inferno\Security\RateLimiter;
use Inferno\Member\ActivityRecorder;
use Inferno\Member\OnlineService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\LocalTime;
use Inferno\Support\Str;
use Inferno\Validation\Field;
use Inferno\View\Engine;
use Inferno\View\Runtime;
use Inferno\View\SafeHtml;
use Inferno\Website\WebsitePages;
use Time\Duration;

use function Inferno\View\absolute_route;
use function Inferno\View\datetime;
use function Inferno\View\message_html;

final class ThreadController extends Controller
{
    public function __construct(
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly ReadTracker $reads,
        private readonly WatchService $watches,
        private readonly PostingService $posting,
        private readonly ModerationService $moderation,
        private readonly PostPresenter $presenter,
        private readonly AlertService $alerts,
        private readonly DraftService $drafts,
        private readonly EditorFiles $editorFiles,
        private readonly Settings $settings,
        private readonly Engine $view,
        private readonly Connection $db,
        private readonly Application $app,
        private readonly PollService $polls,
        private readonly PrefixRepository $prefixes,
        private readonly ThreadFieldRepository $fields,
        private readonly ThreadFieldValues $fieldValues,
        private readonly SuggestionService $suggestions,
        private readonly Articles $articles,
        private readonly PublicContent $public,
        private readonly TagService $tags,
        private readonly ReplyBans $replyBans,
        private readonly ThreadSchedules $schedules,
        private readonly ThreadEvents $events,
        private readonly ThreadEventPresenter $eventPresenter,
        private readonly ThreadHighlights $highlights,
        private readonly SimilarThreads $similar,
        private readonly OnlineService $online,
        private readonly ScheduledThreads $scheduled,
        private readonly RateLimiter $limiter,
        private readonly ActivityRecorder $activity,
        private readonly ForumRules $forumRules,
        private readonly \Inferno\Forum\FeaturedThreads $featuredThreads,
        private readonly WebsitePages $websitePages,
        private readonly \Inferno\Moderation\SavedReplies $savedReplies,
        private readonly \Inferno\Moderation\Macros $macros,
        private readonly EarlyWriting $early,
        private readonly MessageRenderer $renderer,
    ) {
    }

    #[Get('/threads/{id:int}[/{slug:slug}]', name: 'thread')]
    #[CacheForGuests]
    public function show(Request $request, Visitor $visitor, int $id, ?string $slug = null): Response
    {
        try {
            [$thread, $node] = $this->load($visitor, $id);
        } catch (NotFoundException $e) {
            return $this->mergedRedirect($visitor, $id, 'thread') ?? throw $e;
        }
        $perPage = $this->settings->int(Setting::PostsPerPage);
        $page = $request->page();
        // Question threads can be read with the most helpful replies first.
        $byVotes = $thread->isQuestion() && $request->string('order') === 'helpful';
        $canonical = $thread->slug();
        if ($slug !== $canonical && $canonical !== '') {
            return $this->redirect($this->url('thread', ['id' => $thread->id, 'slug' => $canonical], ['page' => $page > 1 ? $page : null, 'order' => $byVotes ? 'helpful' : null]), 301);
        }
        // Changes that came due since the background tasks last ran are made now, so the thread reads as planned.
        // (None of them renames a thread, so the redirect above can come first.)
        $schedules = $this->schedules->forThread($thread->id);
        if ($schedules !== [] && $this->schedules->catchUp($schedules)) {
            [$thread, $node] = $this->load($visitor, $id);
            $schedules = $this->schedules->forThread($thread->id);
        }
        $states = $this->policy->visibleStates($visitor, $thread->nodeId);
        if ($byVotes) {
            [$posts, $pages] = $this->posts->forThreadPageByVotes($thread, $page, $perPage, $states, $visitor->id);
        } else {
            $pages = $thread->pageCount($perPage);
            $posts = $this->posts->forThreadPage($thread, $page, $perPage, $states, $visitor->id);
        }
        if ($page > $pages) {
            return $this->redirect($this->url('thread', ['id' => $thread->id, 'slug' => $canonical], ['page' => $pages > 1 ? $pages : null, 'order' => $byVotes ? 'helpful' : null]), 302);
        }

        $posts = $this->presenter->forReading($visitor, $posts, $thread->isVisible());
        $user = $visitor->user;
        $readTime = $this->reads->threadReadTime($user, $thread);
        // Posts written since the reader was last here, apart from their own (guests have read everything).
        $newPostIds = [];
        foreach ($posts as $post) {
            if ($post->createdAt > $readTime && $post->userId !== $visitor->id) {
                $newPostIds[$post->id] = true;
            }
        }

        // Sorted by votes, a page holds replies from all over the thread: it counts as read once it is all on one page.
        if ($user !== null && $posts !== [] && (!$byVotes || $pages === 1)) {
            $newest = max(array_map(static fn (ForumPost $p): int => $p->createdAt, $posts));
            $this->reads->markThreadRead($user, $thread, $newest, $readTime);
            // Mentions, quotes and reactions of the posts on this page are seen now as well.
            $viewed = $user->alertsUnread === 0 ? 0 : $this->alerts->markContentViewed($user->id, 'thread', $thread->id)
                + $this->alerts->markContentViewed($user->id, 'post', array_map(static fn (ForumPost $p): int => $p->id, $posts));
            if ($viewed > 0) {
                // The header badge was loaded with the member before this request changed it.
                $this->view->share('alertsUnread', max(0, $user->alertsUnread - $viewed));
            }
        }
        // Back in a forum they watch: its e-mails may come again.
        $this->watches->markNodeVisited($visitor->id, $thread->nodeId);
        $this->app->defer(fn () => $this->threads->incrementViews($thread->id));

        // Thread events belong between the posts in the order they were written.
        [$eventsBefore, $eventsAfter] = $byVotes ? [[], []] : ThreadEventPresenter::arrange(
            $this->eventPresenter->present($visitor, $thread, $this->events->forPage($thread->id, $page, $perPage, $page === $pages)),
            array_map(static fn (ForumPost $p): int => $p->id, $posts),
        );

        $first = $posts !== [] && $posts[0]->id === $thread->firstPostId ? $posts[0] : $this->posts->find($thread->firstPostId);
        // What an article shows around its text; on later pages, search engines and link previews still ask for its cover.
        $article = $this->articles->page($visitor, $thread, $first);
        $crumbs = $this->crumbs($node);
        $url = absolute_route('thread', ['id' => $thread->id, 'slug' => $canonical], ['page' => $page > 1 ? $page : null]);
        $tags = $this->tags->forThread($thread->id);
        $mayReply = $this->policy->canReply($visitor, $thread, $node);
        // A ban only matters while the thread takes replies at all.
        $replyBan = $mayReply ? $this->replyBans->against($visitor, $thread) : null;
        $canManageReplyBans = $this->replyBans->canManage($visitor, $thread);
        $draft = $this->drafts->get($visitor->id, 'thread:' . $thread->id);
        // Without JavaScript, "Quote" opens the post's page with the quote added to the reply box.
        $quoted = $mayReply && $replyBan === null && $request->int('quote') > 0 ? $this->posts->findWithAuthor($request->int('quote')) : null;
        if ($quoted !== null && $quoted->threadId === $thread->id && $this->policy->canViewPost($visitor, $quoted, $thread)) {
            $earlier = rtrim($draft['message'] ?? '');
            $draft = [...($draft ?? ['extra' => [], 'attachment_key' => '']), 'message' => ($earlier !== '' ? $earlier . "\n\n" : '') . Formatter::quote($quoted->message, $quoted->username, $quoted->id) . "\n"];
        }
        // The team's saved replies; without JavaScript, choosing one opens the thread with it in the reply box.
        $savedReplies = $mayReply && $replyBan === null ? $this->savedReplies->forVisitor($visitor, $node->id) : [];
        $chosenReply = $request->int('saved_reply') > 0 ? array_find($savedReplies, static fn (\Inferno\Moderation\SavedReply $r): bool => $r->id === $request->int('saved_reply')) : null;
        if ($chosenReply !== null) {
            $earlier = rtrim($draft['message'] ?? '');
            $draft = [...($draft ?? ['extra' => [], 'attachment_key' => '']), 'message' => ($earlier !== '' ? $earlier . "\n\n" : '') . $this->savedReplies->textFor($visitor, $chosenReply, $thread, $node) . "\n"];
        }

        // Guests can write first and sign up afterwards, where a new member could reply.
        $offersReply = $this->early->offersReply($visitor, $thread, $node);

        return $this->render('thread/view', [
            'mustAcceptRules' => $offersReply ? ForumRules::wantConsent($node) : $this->forumRules->mustAccept($visitor, $node),
            'offersEarlyReply' => $offersReply,
            'earlyReply' => $offersReply ? $this->early->keptFor($visitor, $node->id, $thread->id) : null,
            'isFeatured' => $this->featuredThreads->of($thread->id) !== null,
            'commentedPage' => $this->websitePages->ofThread($thread->id),
            'savedReplies' => $savedReplies,
            'hasMacros' => $this->macros->offeredTo($visitor, $node->id) !== [],
            ...$this->presenter->context($visitor, $thread, $node, $posts),
            'article' => $article,
            'canDescribeArticle' => $this->policy->canDescribeArticle($visitor, $thread, $first),
            'summary' => match (true) {
                $article !== null => $article['article']->summary(),
                $first !== null => Str::limit(PlainText::forExcerpt($first->messageHtml), 300),
                default => '',
            },
            // For search engines, which come as guests.
            'structuredData' => !$visitor->isGuest ? null : StructuredData::thread($thread, $first, $posts, $crumbs, $url, array_map(static fn (Tag $t): string => $t->name, $tags), $article['article'] ?? null),
            'feedUrl' => $this->public->isPublicForum($node->id) ? absolute_route('forum.feed', ['id' => $node->id]) : null,
            'page' => $page,
            'pages' => $pages,
            'readTime' => $readTime,
            'newPostIds' => $newPostIds,
            // Sorted by votes, "new" has no single place to start; otherwise the first new post gets the marker.
            'firstNewPostId' => $byVotes ? 0 : (int) array_key_first($newPostIds),
            // New posts on a later page: offered as a jump from here.
            'hasNewLater' => $user !== null && $newPostIds === [] && $page < $pages && $thread->lastPostAt > $readTime,
            'crumbs' => $crumbs,
            'isWatching' => $this->watches->isWatching($visitor->id, $thread->id),
            'canReply' => $mayReply && $replyBan === null,
            // Members can answer a post with a thread of their own, in this forum or another.
            'canBranch' => $this->canReplyAsThread($visitor, $thread, $node),
            // A thread that answers a post says so before its first post.
            'origin' => $page === 1 ? $this->eventPresenter->origin($visitor, $thread) : null,
            'replyBan' => $replyBan,
            'canManageReplyBans' => $canManageReplyBans,
            'replyBanCount' => $canManageReplyBans ? $this->replyBans->countActive($thread->id) : 0,
            'lockChange' => $this->schedules->nextLockChange($thread, $schedules),
            'canSchedule' => $this->schedules->canManage($visitor, $thread),
            'scheduleCount' => count($schedules),
            'canModerate' => $this->policy->canModerate($visitor, $thread->nodeId),
            'draft' => $draft,
            'files' => $this->editorFiles->forText($visitor->id, 'r' . $visitor->id . '-' . $thread->id, $visitor->can(Permission::UploadAttachments, $node->id), $draft['attachment_key'] ?? ''),
            'deletion' => $thread->state === ContentState::Deleted ? $this->deletionInfo('thread', $thread->id) : null,
            'moveTargets' => $visitor->can(Permission::ModMoveThreads, $thread->nodeId) ? $this->moveTargets($visitor, $thread) : [],
            'eventsBefore' => $eventsBefore,
            'eventsAfter' => $eventsAfter,
            'lastPostId' => $posts === [] ? 0 : max(array_map(static fn (ForumPost $p): int => $p->id, $posts)),
            'isLastPage' => $page === $pages,
            'order' => $byVotes ? 'helpful' : 'oldest',
            // Live updates add new replies at the end, which is only right in the order they were written.
            'liveUpdates' => $page === $pages && !$byVotes,
            'facts' => $page === 1 ? $this->fieldValues->of($thread) : [],
            'canChangeFacts' => $this->policy->canEditTitle($visitor, $thread) && $this->fields->forNode($thread->nodeId) !== [],
            'pollView' => $thread->hasPoll ? $this->polls->view($visitor, $thread) : null,
            'prefixChoices' => $this->prefixChoices($thread),
            'solution' => $thread->isSolved() ? $this->posts->findWithAuthor($thread->solutionPostId) : null,
            'suggestion' => $thread->isSuggestion() ? $this->suggestion($visitor, $thread, $node) : null,
            // Below the opening post, in the order the replies were written; sorted by votes they come first anyway.
            'highlights' => $page === 1 && !$byVotes ? $this->highlights->forThread($thread, $visitor->id) : [],
            // Further reading where the thread ends.
            'similarThreads' => $page === $pages && $thread->state === ContentState::Visible
                ? $this->similar->forThread($thread, $this->nodes->tree()->readableForumIds($visitor->permissions))
                : [],
            'nodeTitles' => array_map(static fn (Node $n): string => $n->title, $this->nodes->tree()->all()),
            'readers' => $visitor->can(Permission::ViewOnline) ? $this->online->reading('thread', $thread->id, $this->activity->keyFor($visitor, $request), $visitor->can(Permission::AdminMembers)) : null,
            'canAddPoll' => !$thread->hasPoll && $this->policy->canManagePoll($visitor, $thread) && $visitor->can(Permission::CreatePoll, $thread->nodeId),
            'postBulkActions' => $this->policy->bulkPostActions($visitor, $thread->nodeId),
            'canMerge' => $this->policy->canMoveContent($visitor, $thread->nodeId),
            'returnUrl' => $request->target(),
            'tags' => $tags,
            'canEditTags' => $this->policy->canEditTags($visitor, $thread),
            'maxTags' => $this->settings->int(Setting::MaxTagsPerThread),
        ]);
    }

    #[Get('/threads/{id:int}/unread', name: 'thread.unread')]
    public function unread(Visitor $visitor, int $id): Response
    {
        try {
            [$thread] = $this->load($visitor, $id);
        } catch (NotFoundException $e) {
            return $this->mergedRedirect($visitor, $id, 'thread.unread') ?? throw $e;
        }
        $post = $visitor->user !== null ? $this->posts->firstUnread($thread->id, $this->reads->threadReadTime($visitor->user, $thread)) : null;
        return $this->redirectTo('post', ['id' => $post->id ?? $thread->lastPostId]);
    }

    #[Get('/threads/{id:int}/latest', name: 'thread.latest')]
    public function latest(Visitor $visitor, int $id): Response
    {
        try {
            [$thread] = $this->load($visitor, $id);
        } catch (NotFoundException $e) {
            return $this->mergedRedirect($visitor, $id, 'thread.latest') ?? throw $e;
        }
        return $this->redirectTo('post', ['id' => $thread->lastPostId]);
    }

    #[Get('/forums/{id:int}/post-thread', name: 'thread.create')]
    public function createForm(Request $request, Visitor $visitor, int $id): Response
    {
        if ($visitor->isGuest) {
            return $this->earlyForm($visitor, $this->nodes->find($id));
        }
        $node = $this->postableNode($visitor, $id);
        // A thread can answer a post the member may see; it starts with a quote of that post.
        $replyId = max(0, $request->int('reply_to'));
        [$replyTo, $source] = $replyId > 0 ? ($this->replyTarget($visitor, $replyId) ?? $this->notFound()) : [null, null];
        $draftKey = $replyTo !== null ? 'reply:' . $replyTo->id : 'node:' . $node->id;
        $draft = $this->drafts->get($visitor->id, $draftKey);
        return $this->render('thread/create', [
            'node' => $node,
            'crumbs' => $this->crumbs($node),
            'draft' => $draft,
            'draftKey' => $draftKey,
            // A draft first, then the quote of the post being answered, then the forum's template.
            'message' => $draft['message'] ?? ($replyTo !== null ? Formatter::quote($replyTo->message, $replyTo->username, $replyTo->id) . "\n" : $node->threadTemplate),
            'mustAcceptRules' => $this->forumRules->mustAccept($visitor, $node),
            'replyTo' => $replyTo,
            'replySource' => $source,
            'canChooseForum' => $replyTo !== null && count($this->postableForums($visitor)[1]) > 1,
            'files' => $this->editorFiles->forText($visitor->id, 'n' . $visitor->id . '-' . $node->id, $visitor->can(Permission::UploadAttachments, $node->id), $draft['attachment_key'] ?? ''),
            'canCreatePoll' => $this->policy->canCreatePoll($visitor, $node),
            'prefixes' => $this->prefixes->forNode($node->id),
            'fields' => $this->fields->forNode($node->id),
            'canTag' => $this->policy->canTag($visitor, $node),
            'maxTags' => $this->settings->int(Setting::MaxTagsPerThread),
            'canSchedule' => $this->policy->canScheduleThread($visitor, $node),
            'schedule' => self::scheduleField(),
        ]);
    }

    /**
     * The limits of a "publish on" field, in the visitor's time zone.
     *
     * @return array{earliest: string, latest: string, timezone: string}
     */
    public static function scheduleField(): array
    {
        $now = Runtime::clock()->timestamp();
        return [
            'earliest' => LocalTime::field($now + ScheduledThreads::MIN_LEAD),
            'latest' => LocalTime::field($now + ScheduledThreads::MAX_DAYS * 86_400),
            'timezone' => Runtime::timezone()->getName(),
        ];
    }

    #[Post('/forums/{id:int}/post-thread')]
    public function create(Request $request, Visitor $visitor, int $id): Response
    {
        if ($visitor->isGuest) {
            $this->early->keepThread($request, $visitor, $this->nodes->find($id));
            return $this->signInToPost($request, $visitor, $this->url('forum', ['id' => $id]));
        }
        $node = $this->postableNode($visitor, $id);
        // Report problems in the thread and in the poll together.
        $errors = [];
        $input = null;
        $poll = null;
        try {
            $input = $this->validate($request, [
                'title' => Field::text()->required()->min(3)->max(150),
                'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
                'attachment_key' => Field::text()->max(64)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors;
        }
        try {
            $poll = $this->policy->canCreatePoll($visitor, $node) ? PollForm::read($request->body, optional: true) : null;
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        $prefixId = max(0, $request->int('prefix_id'));
        try {
            $this->posting->checkPrefix($node, $prefixId);
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        $answers = [];
        try {
            $answers = $this->fieldValues->check($node, $this->fieldValues->sent($node, $request->body));
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        $tags = [];
        try {
            $tags = $this->policy->canTag($visitor, $node) ? $this->tags->parse($request->string('tags')) : [];
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        // A time to publish it at schedules the thread instead.
        $publishAt = trim($request->string('publish_at'));
        if ($publishAt !== '') {
            if (!$this->policy->canScheduleThread($visitor, $node)) {
                throw new ForbiddenException();
            }
            try {
                $this->scheduled->checkTime($publishAt);
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }
        if ($errors !== [] || $input === null) {
            throw new ValidationException($errors);
        }
        // The post the thread answers, while the member may still see it; otherwise the thread stands on its own.
        $replyId = max(0, $request->int('reply_to'));
        $replyTo = $replyId > 0 ? ($this->replyTarget($visitor, $replyId)[0] ?? null) : null;
        $type = ThreadType::tryFrom($request->string('thread_type')) ?? ThreadType::Discussion;

        if ($publishAt !== '') {
            $wait = $this->limiter->hit(RateLimiter::bucket('thread-schedule-new', (string) $visitor->id), 30, Duration::fromHours(1));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
            }
            $scheduled = $this->scheduled->schedule($visitor, $node, $input->string('title'), $input->string('message'), $input->string('attachment_key'), $poll, $prefixId, $type, $tags, $replyTo, $publishAt, $answers);
            $this->drafts->delete($visitor->id, $replyId > 0 ? 'reply:' . $replyId : 'node:' . $node->id);
            $this->flash($this->t('scheduled.created', ['date' => datetime($scheduled->publishAt, 'long')]));
            return $this->redirectTo('scheduled');
        }

        $this->forumRules->confirm($visitor, $node, $request->bool('accept_rules'));
        $thread = $this->posting->createThread(
            $visitor,
            $node,
            $input->string('title'),
            $input->string('message'),
            $input->string('attachment_key'),
            $poll,
            $prefixId,
            $type,
            $tags,
            replyTo: $replyTo,
            answers: $answers,
        );
        $this->drafts->delete($visitor->id, $replyId > 0 ? 'reply:' . $replyId : 'node:' . $node->id);
        $this->flash($this->t($thread->state === ContentState::Visible ? 'posting.thread_created' : 'posting.thread_created_moderated'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * Answers a post with a new thread: in the post's own forum where the
     * visitor may start threads there, otherwise in a forum they choose.
     */
    #[Get('/posts/{id:int}/new-thread', name: 'post.new_thread', middleware: [RequireMember::class])]
    public function replyAsThread(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $source] = $this->replyTarget($visitor, $id) ?? $this->notFound();
        [$forums, $postable] = $this->postableForums($visitor);
        if ($postable === []) {
            throw new ForbiddenException();
        }
        $forumId = $request->int('forum');
        if ($forumId === 0 && !$request->bool('choose')) {
            $forumId = $source->nodeId;
        }
        if (isset($postable[$forumId])) {
            return $this->redirectTo('thread.create', ['id' => $forumId], ['reply_to' => $post->id]);
        }
        return $this->render('thread/choose-forum', [
            'post' => $post,
            'source' => $source,
            'forums' => $forums,
            'postableIds' => $postable,
            'selected' => isset($postable[$source->nodeId]) ? $source->nodeId : (int) array_key_first($postable),
        ]);
    }

    /**
     * The form for a guest, whose thread is posted once they have signed up
     * or in; with what they wrote before, if they come back to change it.
     */
    private function earlyForm(Visitor $visitor, ?Node $node): Response
    {
        if ($node === null || !$this->early->offersThread($visitor, $node)) {
            throw new LoginRequiredException();
        }
        $kept = $this->early->keptFor($visitor, $node->id);
        if ($kept !== null && Runtime::oldInput('title') === null) {
            Runtime::setOldInput([
                'title' => $kept->title,
                'message' => $kept->message,
                'prefix_id' => (string) $kept->prefixId,
                'thread_type' => $kept->type->value,
                'tags' => implode(', ', $kept->tags),
                ...ThreadFieldValues::toInput($kept->answers),
            ]);
        }
        return $this->render('early/thread', [
            'node' => $node,
            'crumbs' => $this->crumbs($node),
            'prefixes' => $this->prefixes->forNode($node->id),
            'fields' => $this->fields->forNode($node->id),
            'canTag' => $this->early->offersTags($node),
            'maxTags' => $this->settings->int(Setting::MaxTagsPerThread),
            'mustAcceptRules' => ForumRules::wantConsent($node),
        ]);
    }

    /** A guest's text is kept: on to signing up or in, and back to $url if there is nothing else to show. */
    private function signInToPost(Request $request, Visitor $visitor, string $url): Response
    {
        $visitor->session->set(Landing::INTENDED, $url);
        $next = $this->url($this->early->nextStep($request, $visitor));
        return $request->wantsJson() ? $this->json(['redirect' => $next]) : $this->redirect($next);
    }

    #[Post('/threads/{id:int}/reply', name: 'thread.reply')]
    public function reply(Request $request, Visitor $visitor, int $id): Response
    {
        try {
            if ($visitor->isGuest) {
                $thread = $this->threads->find($id);
                $this->early->keepReply($request, $visitor, $thread, $thread !== null ? $this->nodes->find($thread->nodeId) : null);
                return $this->signInToPost($request, $visitor, $this->url('thread', ['id' => $id]));
            }
            [$thread, $node] = $this->load($visitor, $id);
            $input = $this->validate($request, [
                'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
                'attachment_key' => Field::text()->max(64)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
            ]);
            $this->forumRules->confirm($visitor, $node, $request->bool('accept_rules'));
            $post = $this->posting->reply($visitor, $thread, $node, $input->string('message'), $input->string('attachment_key'));
        } catch (ValidationException $e) {
            // The reply box is below the posts: without JavaScript, that is where the page opens.
            throw $e->at('reply');
        }
        $this->drafts->delete($visitor->id, 'thread:' . $thread->id);
        $visible = $post->state === ContentState::Visible;

        if ($request->wantsJson()) {
            $url = $this->url('post', ['id' => $post->id]);
            $message = $this->t($visible ? 'posting.reply_posted' : 'posting.reply_moderated');
            // Everything after the page's last post comes along, also what others wrote meanwhile.
            $posts = $request->bool('last_page') ? $this->presenter->forReading($visitor, $this->posts->newerThan($thread->id, max(0, $request->int('after')), 50, $visitor->id), $thread->isVisible()) : [];
            $shown = array_map(static fn (ForumPost $p): int => $p->id, $posts);
            // Replied from an earlier page, or too much was written meanwhile: the reply is shown where it is, on the last page.
            if ($posts === [] || !in_array($post->id, $shown, true)) {
                $this->flash($message);
                return $this->json(['post_id' => $post->id, 'moderated' => !$visible, 'message' => $message, 'redirect' => $url, 'url' => $url]);
            }
            $fresh = $this->threads->find($thread->id) ?? $thread;
            $context = $this->presenter->context($visitor, $fresh, $node, $posts) + ['canReply' => $this->presenter->canReply($visitor, $fresh, $node)];
            if ($visitor->user !== null) {
                // All of it is on the member's screen now.
                $this->reads->markThreadRead($visitor->user, $fresh, max(array_map(static fn (ForumPost $p): int => $p->createdAt, $posts)), $this->reads->threadReadTime($visitor->user, $fresh));
            }
            return $this->json([
                'post_id' => $post->id,
                'moderated' => !$visible,
                'message' => $message,
                'html' => implode('', array_map(fn (ForumPost $p): string => $this->view->render('thread/_post', ['post' => $p, ...$context, 'isNew' => true]), $posts)),
                'last_id' => max($shown),
                'url' => $url,
            ]);
        }
        $this->flash($this->t($visible ? 'posting.reply_posted' : 'posting.reply_moderated'));
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    /**
     * Posts added since the visitor loaded the page (live updates).
     */
    #[Get('/threads/{id:int}/updates', name: 'thread.updates')]
    public function updates(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $after = max(0, $request->int('after'));
        $posts = $this->presenter->forReading($visitor, $this->posts->newerThan($thread->id, $after, 20), $thread->isVisible());
        if ($request->bool('render') && $posts !== []) {
            $context = $this->presenter->context($visitor, $thread, $node, $posts) + ['canReply' => $this->presenter->canReply($visitor, $thread, $node)];
            $html = implode('', array_map(fn (ForumPost $p): string => $this->view->render('thread/_post', ['post' => $p, ...$context, 'isNew' => true]), $posts));
            if ($visitor->user !== null) {
                $this->reads->markThreadRead($visitor->user, $thread, max(array_map(static fn (ForumPost $p): int => $p->createdAt, $posts)), $this->reads->threadReadTime($visitor->user, $thread));
            }
            return $this->json(['count' => count($posts), 'html' => $html, 'last_id' => max(array_map(static fn (ForumPost $p): int => $p->id, $posts))]);
        }
        return $this->json(['count' => count($posts), 'last_id' => $posts === [] ? $after : max(array_map(static fn (ForumPost $p): int => $p->id, $posts))]);
    }

    #[Post('/threads/{id:int}/watch', name: 'thread.watch', middleware: [RequireMember::class])]
    public function watch(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $watching = $this->watches->isWatching($visitor->id, $thread->id);
        if ($watching) {
            $this->watches->unwatch($visitor->id, $thread->id);
        } else {
            $this->watches->watch($visitor->id, $thread->id, $request->bool('email') || ($visitor->user->emailOnWatch ?? false));
        }
        $message = $this->t($watching ? 'forum.watch_removed' : 'forum.watch_added');
        if ($request->wantsJson()) {
            return $this->json(['watching' => !$watching, 'message' => $message]);
        }
        $this->flash($message);
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    #[Post('/threads/{id:int}/moderate', name: 'thread.moderate', middleware: [RequireMember::class])]
    public function moderate(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $action = $request->string('action');
        $reason = mb_substr($request->string('reason'), 0, 255);

        match ($action) {
            'lock', 'unlock' => $this->moderation->setLocked($visitor, $thread, $action === 'lock'),
            'stick', 'unstick' => $this->moderation->setSticky($visitor, $thread, $action === 'stick'),
            'sink', 'unsink' => $this->moderation->setSunk($visitor, $thread, $action === 'sink'),
            'delete' => $this->moderation->deleteThread($visitor, $thread, $request->bool('hard'), $reason),
            'restore' => $this->moderation->restoreThread($visitor, $thread),
            'approve' => $this->moderation->approveThread($visitor, $thread),
            'rename' => $this->moderation->rename($visitor, $thread, $request->string('title'), array_key_exists('prefix_id', $request->body) ? max(0, $request->int('prefix_id')) : null),
            'move' => $this->moderation->move($visitor, $thread, $this->nodes->find($request->int('node_id')) ?? $this->notFound()),
            default => throw new ForbiddenException(),
        };

        $this->flash($this->t('common.saved'));
        $fresh = $this->threads->find($thread->id);
        if ($fresh === null || !$this->policy->canViewThread($visitor, $fresh)) {
            $node = $this->nodes->find($thread->nodeId);
            return $this->redirectTo('forum', ['id' => $thread->nodeId, 'slug' => $node->slug ?? '']);
        }
        return $this->redirectTo('thread', ['id' => $fresh->id, 'slug' => $fresh->slug()]);
    }

    /**
     * What a suggestion says about itself: the visitor's vote, the team's
     * answer, and the suggestions it repeats or is repeated by, as far as
     * the visitor may see them.
     *
     * @return array{voted: bool, votesLeft: int|null, note: SafeHtml|null, since: int, original: Thread|null, duplicates: list<Thread>}
     */
    private function suggestion(Visitor $visitor, Thread $thread, Node $node): array
    {
        $answer = $this->suggestions->answer($thread);
        $note = $answer?->string('note') ?? '';
        $original = $thread->suggestionStatus === SuggestionStatus::Duplicate && $thread->duplicateOf > 0 ? $this->threads->find($thread->duplicateOf) : null;
        return [
            'voted' => $this->suggestions->hasVoted($visitor->id, $thread->id),
            'votesLeft' => $this->suggestions->votesLeft($visitor, $node),
            'note' => $note === '' ? null : message_html($this->renderer->render($note, allowImages: false)->html),
            'since' => $answer->createdAt ?? 0,
            'original' => $original !== null && $this->policy->canViewThread($visitor, $original) ? $original : null,
            'duplicates' => array_values(array_filter(
                $this->suggestions->duplicates($thread),
                fn (Thread $duplicate): bool => $this->policy->canViewThread($visitor, $duplicate),
            )),
        ];
    }

    /**
     * A merged thread's old address leads to the thread its posts went to,
     * for visitors who can see that thread.
     */
    private function mergedRedirect(Visitor $visitor, int $id, string $route): ?Response
    {
        $targetId = $this->threads->redirectTarget($id);
        $target = $targetId !== null ? $this->threads->find($targetId) : null;
        if ($target === null || !$this->policy->canViewThread($visitor, $target)) {
            return null;
        }
        $parameters = $route === 'thread' ? ['id' => $target->id, 'slug' => $target->slug()] : ['id' => $target->id];
        return $this->redirect($this->url($route, $parameters), 301);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            // Never confirm the existence of content the visitor may not see.
            $this->notFound();
        }
        return [$thread, $node];
    }

    /**
     * The post a new thread would answer: a visible post the visitor can
     * see, in a visible thread.
     *
     * @return array{ForumPost, Thread}|null
     */
    private function replyTarget(Visitor $visitor, int $postId): ?array
    {
        $post = $this->posts->findWithAuthor($postId);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || $post->state !== ContentState::Visible || $thread->state !== ContentState::Visible
            || !$this->policy->canViewPost($visitor, $post, $thread)) {
            return null;
        }
        return [$post, $thread];
    }

    /** Whether the visitor may answer posts in this thread with a thread of their own, in its forum or another. */
    private function canReplyAsThread(Visitor $visitor, Thread $thread, Node $node): bool
    {
        return $visitor->user !== null
            && $thread->state === ContentState::Visible
            && ($this->policy->canPostThread($visitor, $node) || $this->postableForums($visitor)[1] !== []);
    }

    /**
     * The forums where the visitor may start threads, with the categories
     * and forums above them so the list reads like the board.
     *
     * @return array{list<array{node: Node, depth: int}>, array<int, true>} the list, and the ids of the forums that take threads
     */
    private function postableForums(Visitor $visitor): array
    {
        $tree = $this->nodes->tree()->visibleTo($visitor->permissions);
        $postable = [];
        foreach ($tree->all() as $node) {
            if ($this->policy->canViewNode($visitor, $node) && $this->policy->canPostThread($visitor, $node)) {
                $postable[$node->id] = true;
            }
        }
        $shown = $postable;
        foreach (array_keys($postable) as $id) {
            foreach ($tree->ancestors($id) as $ancestor) {
                $shown[$ancestor->id] = true;
            }
        }
        return [array_values(array_filter($tree->flatten(), static fn (array $entry): bool => isset($shown[$entry['node']->id]))), $postable];
    }

    private function postableNode(Visitor $visitor, int $id): Node
    {
        $node = $this->nodes->find($id);
        if ($node === null || $node->type !== NodeType::Forum || !$this->policy->canViewNode($visitor, $node)) {
            $this->notFound();
        }
        if (!$this->policy->canPostThread($visitor, $node)) {
            throw new ForbiddenException();
        }
        return $node;
    }

    /**
     * @return list<array{title: string, url: string}>
     */
    private function crumbs(Node $node): array
    {
        $chain = [...$this->nodes->tree()->ancestors($node->id), $node];
        return array_map(fn (Node $n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $chain);
    }

    /**
     * Prefixes the thread can be given when it is renamed: those its forum
     * offers, plus the one it has (which may no longer be offered).
     *
     * @return list<\Inferno\Forum\ThreadPrefix>
     */
    private function prefixChoices(Thread $thread): array
    {
        $choices = $this->prefixes->forNode($thread->nodeId);
        $current = $this->prefixes->find($thread->prefixId);
        if ($current !== null && !in_array($current, $choices, true)) {
            $choices[] = $current;
        }
        return $choices;
    }

    /**
     * @return list<array{node: Node, depth: int, allowed: bool}>
     */
    private function moveTargets(Visitor $visitor, Thread $thread): array
    {
        // Every forum stays listed, to show where the forums are; those the moderator may not move into are not offered.
        return array_map(
            fn (array $entry): array => $entry + ['allowed' => $entry['node']->type === NodeType::Forum && $this->policy->canMoveContent($visitor, $entry['node']->id)],
            array_values(array_filter(
                $this->nodes->tree()->visibleTo($visitor->permissions)->flatten(),
                static fn (array $entry): bool => $entry['node']->id !== $thread->nodeId,
            )),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function deletionInfo(string $type, int $id): ?array
    {
        return $this->db->first('SELECT username, reason, deleted_at FROM deletion_log WHERE content_type = ? AND content_id = ?', [$type, $id]);
    }
}
