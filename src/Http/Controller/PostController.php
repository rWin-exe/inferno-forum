<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\AlertType;
use Inferno\Attachment\EditorFiles;
use Inferno\Auth\Visitor;
use Inferno\Formatter\Formatter;
use Inferno\Forum\Articles;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\AuthorNotices;
use Inferno\Moderation\ModerationService;
use Inferno\Permission\Permission;
use Inferno\Reaction\ReactionRepository;
use Inferno\Reaction\ReactionService;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\IgnoreService;
use Inferno\Validation\Field;
use Inferno\View\Engine;
use Time\Duration;

final class PostController extends Controller
{
    /** Quotes inserted into one reply at most, as collected with "Add to quote". */
    public const int MAX_QUOTES = 30;

    /** Characters of a selected passage at most; the quote itself is shortened like any other. */
    public const int MAX_PASSAGE = 10_000;

    public function __construct(
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly PostingService $posting,
        private readonly ModerationService $moderation,
        private readonly ReactionService $reactionService,
        private readonly ReactionRepository $reactions,
        private readonly ReportService $reports,
        private readonly RateLimiter $limiter,
        private readonly Settings $settings,
        private readonly Engine $view,
        private readonly \Inferno\Forum\PostPresenter $presenter,
        private readonly \Inferno\Moderation\ReportHolds $holds,
        private readonly AuthorNotices $notices,
        private readonly Articles $articles,
        private readonly EditorFiles $editorFiles,
        private readonly IgnoreService $ignores,
    ) {
    }

    /** Permalink: redirects to the page of the thread that contains the post. */
    #[Get('/posts/{id:int}', name: 'post')]
    public function show(Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $page = $this->posts->pageOf($post, $thread, $this->settings->int(Setting::PostsPerPage));
        return $this->redirect($this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()], ['page' => $page > 1 ? $page : null], 'post-' . $post->id), 302);
    }

    #[Get('/posts/{id:int}/edit', name: 'post.edit', middleware: [RequireMember::class])]
    public function editForm(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread, $node] = $this->load($visitor, $id);
        if (!$this->policy->canEditPost($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $data = [
            'post' => $post,
            'thread' => $thread,
            'node' => $node,
            'canEditTitle' => $post->isFirstPost($thread) && $this->policy->canEditTitle($visitor, $thread),
            'files' => $this->editorFiles->forPost($visitor->id, $post, $visitor->can(Permission::UploadAttachments, $node->id)),
        ];
        return $request->wantsFragment()
            ? $this->render('post/_edit-form', $data)
            : $this->render('post/edit', $data);
    }

    #[Post('/posts/{id:int}/edit', name: 'post.update', middleware: [RequireMember::class])]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread, $node] = $this->load($visitor, $id);
        $input = $this->validate($request, [
            'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
            'title' => Field::text()->max(150),
            'attachment_key' => Field::text()->max(64)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
            'remove_files' => Field::intList(),
        ]);
        $updated = $this->posting->edit(
            $visitor,
            $post,
            $thread,
            $input->string('message'),
            $input->string('attachment_key'),
            $input->string('title') !== '' ? $input->string('title') : null,
            removeFiles: $input->ints('remove_files'),
        );

        if ($request->wantsJson()) {
            $fresh = $this->threads->find($thread->id) ?? $thread;
            [$updated] = $this->presenter->forReading($visitor, [$updated], $fresh->isVisible());
            $context = $this->presenter->context($visitor, $fresh, $node, [$updated]) + [
                'canReply' => $this->presenter->canReply($visitor, $fresh, $node),
                'article' => $updated->isFirstPost($fresh) ? $this->articles->page($visitor, $fresh, $updated) : null,
            ];
            return $this->json([
                'message' => $this->t('posting.post_updated'),
                'html' => $this->view->render('thread/_post', ['post' => $updated, ...$context]),
                'title' => $fresh->title,
            ]);
        }
        $this->flash($this->t('posting.post_updated'));
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Post('/posts/{id:int}/delete', name: 'post.delete', middleware: [RequireMember::class])]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread, $node] = $this->load($visitor, $id);
        $isThread = $post->isFirstPost($thread);
        $reason = $request->string('reason');
        $this->moderation->deletePost($visitor, $post, $thread, $request->bool('hard'), $reason);
        // Said once: not again when something deleted before is now deleted for good.
        if ($request->bool('tell_author') && ($isThread ? $thread->state : $post->state) !== ContentState::Deleted) {
            $this->notices->removed($visitor, AlertType::ContentDeleted, [[$thread, $post]], $reason);
        }
        $this->flash($this->t($isThread ? 'posting.thread_deleted' : 'posting.post_deleted'));

        $fresh = $this->threads->find($thread->id);
        if ($fresh === null || !$this->policy->canViewThread($visitor, $fresh)) {
            return $this->redirectTo('forum', ['id' => $node->id, 'slug' => $node->slug]);
        }
        $remaining = $this->posts->find($post->id);
        return $remaining !== null && $this->policy->canViewPost($visitor, $remaining, $fresh)
            ? $this->redirectTo('post', ['id' => $post->id])
            : $this->redirectTo('thread.latest', ['id' => $fresh->id]);
    }

    #[Post('/posts/{id:int}/restore', name: 'post.restore', middleware: [RequireMember::class])]
    public function restore(Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $this->moderation->restorePost($visitor, $post, $thread);
        $this->flash($this->t('posting.post_restored'));
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Post('/posts/{id:int}/approve', name: 'post.approve', middleware: [RequireMember::class])]
    public function approve(Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        if ($post->isFirstPost($thread)) {
            $this->moderation->approveThread($visitor, $thread);
        } else {
            $this->moderation->approvePost($visitor, $post, $thread);
        }
        $this->flash($this->t('posting.post_approved'));
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Post('/posts/{id:int}/react', name: 'post.react', middleware: [RequireMember::class])]
    public function react(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $wait = $this->limiter->hit(RateLimiter::bucket('react', (string) $visitor->id), 30, Duration::fromMinutes(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $result = $this->reactionService->react($visitor, $post, $thread, $request->int('reaction_id'));

        if ($request->wantsJson()) {
            $fresh = $this->posts->find($post->id) ?? $post;
            return $this->json([
                ...$result,
                'html' => $this->view->render('thread/_reaction-summary', [
                    'post' => $fresh,
                    'allReactions' => $this->reactions->all(),
                    'names' => $this->reactions->latestNames([$fresh], [$visitor->id, ...$this->ignores->ignoredIds($visitor->id)])[$fresh->id] ?? [],
                    'mine' => $result['reaction_id'] !== null,
                ]),
            ]);
        }
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Get('/posts/{id:int}/reactions', name: 'post.reactions')]
    public function reactions(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $data = ['post' => $post, 'thread' => $thread, 'reactors' => $this->reactions->reactors($post->id), 'allReactions' => $this->reactions->all()];
        return $request->wantsFragment() ? $this->render('post/_reactions', $data) : $this->render('post/reactions', $data);
    }

    /**
     * Markdown for quoting a post in the editor. Without JavaScript the link
     * opens the post's page with the quote already in the reply box.
     */
    #[Get('/posts/{id:int}/quote', name: 'post.quote')]
    public function quote(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        if (!$request->wantsJson()) {
            $page = $this->posts->pageOf($post, $thread, $this->settings->int(Setting::PostsPerPage));
            return $this->redirect($this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()], ['page' => $page > 1 ? $page : null, 'quote' => $post->id], 'reply'), 302);
        }
        return $this->json(['markdown' => Formatter::quote($post->message, $post->username, $post->id)]);
    }

    /**
     * The quotes a member collected for one reply, whole posts and selected
     * passages, each built the way a single quote is. A quote of a post the
     * member cannot see (any more) comes back as null, in its place.
     *
     * Each item is {post} for a whole post, {post, text} for a passage of it,
     * or {post, quote, name, text} for a passage selected inside a quote in
     * that post: it is credited to the quoted post if the member may see it,
     * else only to the name the quote shows.
     */
    #[Post('/posts/quotes', name: 'post.quotes', middleware: [RequireMember::class])]
    public function quotes(Request $request, Visitor $visitor): Response
    {
        $items = $request->input('quotes');
        if (!is_array($items) || $items === [] || !array_is_list($items) || count($items) > self::MAX_QUOTES) {
            throw new ValidationException(['quotes' => $this->t('validation.invalid')]);
        }
        return $this->json(['quotes' => array_map(fn (mixed $item): ?string => is_array($item) ? $this->quoteOf($visitor, $item) : null, $items)]);
    }

    /**
     * @param array<mixed> $item
     */
    private function quoteOf(Visitor $visitor, array $item): ?string
    {
        $post = $this->find($visitor, self::id($item['post'] ?? null))[0] ?? null;
        if ($post === null) {
            return null;
        }
        if (!array_key_exists('text', $item)) {
            return Formatter::quote($post->message, $post->username, $post->id);
        }
        $text = $item['text'];
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_PASSAGE) {
            return null;
        }
        if (!array_key_exists('quote', $item)) {
            return Formatter::quote($text, $post->username, $post->id);
        }
        $quoted = $this->find($visitor, self::id($item['quote']))[0] ?? null;
        if ($quoted !== null) {
            return Formatter::quote($text, $quoted->username, $quoted->id);
        }
        return Formatter::quote($text, is_string($item['name'] ?? null) ? mb_substr($item['name'], 0, 100) : '', 0);
    }

    #[Get('/posts/{id:int}/report', name: 'post.report', middleware: [RequireMember::class])]
    public function reportForm(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        if (!$this->policy->canReport($visitor, $post->userId)) {
            throw new ForbiddenException();
        }
        $data = ['post' => $post, 'thread' => $thread];
        return $request->wantsFragment() ? $this->render('post/_report-form', $data) : $this->render('post/report', $data);
    }

    #[Post('/posts/{id:int}/report', middleware: [RequireMember::class])]
    public function report(Request $request, Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        if (!$this->policy->canReport($visitor, $post->userId)) {
            throw new ForbiddenException();
        }
        $input = $this->validate($request, ['reason' => Field::textarea()->required()->min(5)->max(2000)]);
        $wait = $this->limiter->hit(RateLimiter::bucket('report', (string) $visitor->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $held = $this->holds->afterReport($this->reports->reportPost($visitor, $post, $thread, $input->string('reason')));
        $message = $this->t('moderation.report_received');
        if ($request->wantsJson()) {
            return $this->json(['message' => $message, 'held' => $held]);
        }
        $this->flash($message);
        // A post the report made the board hold is out of sight now; its thread, or its forum, is not.
        return match (true) {
            !$held => $this->redirectTo('post', ['id' => $post->id]),
            $post->id === $thread->firstPostId => $this->redirectTo('forum', ['id' => $thread->nodeId]),
            default => $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]),
        };
    }

    /**
     * @return array{0: ForumPost, 1: Thread, 2: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        return $this->find($visitor, $id) ?? $this->notFound();
    }

    private static function id(mixed $value): int
    {
        $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        return $id !== false && $id > 0 ? $id : 0;
    }

    /**
     * The post with its thread and forum, if the visitor may see it.
     *
     * @return array{0: ForumPost, 1: Thread, 2: Node}|null
     */
    private function find(Visitor $visitor, int $id): ?array
    {
        $post = $id > 0 ? $this->posts->findWithAuthor($id) : null;
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($post === null || $thread === null || $node === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            return null;
        }
        return [$post, $thread, $node];
    }
}
