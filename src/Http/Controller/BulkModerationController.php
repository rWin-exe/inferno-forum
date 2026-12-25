<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadLocator;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\AuthorNotices;
use Inferno\Moderation\BulkModeration;
use Inferno\Moderation\ContentMover;
use Inferno\Moderation\Macros;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\UserRepository;

/**
 * Moderating several threads or posts at once ("inline moderation").
 *
 * The selection is posted from a forum or thread page. Actions without
 * options apply right away; deleting, moving and merging first show a page
 * with the selection and their options, which also works without JavaScript.
 */
#[RouteGroup(prefix: '/mod', name: 'mod.', middleware: [RequireMember::class])]
final class BulkModerationController extends Controller
{
    private const array THREAD_STEPS = ['delete', 'move', 'merge'];
    private const array POST_STEPS = ['delete', 'move'];

    public function __construct(
        private readonly BulkModeration $bulk,
        private readonly ContentMover $mover,
        private readonly Macros $macros,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly NodeRepository $nodes,
        private readonly UserRepository $users,
        private readonly ForumPolicy $policy,
        private readonly ThreadLocator $locator,
    ) {
    }

    #[Post('/threads', name: 'threads')]
    public function threads(Request $request, Visitor $visitor): Response
    {
        $threads = $this->selectedThreads($visitor, $request->intList('ids'));
        $action = $request->string('action');
        $return = $request->string('return');
        if ($threads === [] || $action === '') {
            $this->flash($this->t($threads === [] ? 'moderation.nothing_selected' : 'moderation.choose_action'), 'error');
            return $this->safeRedirect($return, $this->url('home'));
        }
        $ids = array_map(static fn (Thread $t): int => $t->id, $threads);
        // A macro: offered in the forum of at least one of the threads to someone who moderates it.
        if (preg_match('/^macro-(\d+)$/', $action, $match) === 1) {
            $macro = $this->macros->find((int) $match[1]);
            if ($macro === null || !array_any($threads, fn (Thread $t): bool => $macro->isOfferedIn($t->nodeId) && $this->policy->canModerate($visitor, $t->nodeId))) {
                throw new ForbiddenException();
            }
            $result = $this->macros->runMany($visitor, $macro, $ids);
            $skipped = array_map(static fn (array $s): string => '“' . $s['title'] . '”: ' . $s['reason'], array_slice($result['skipped'], 0, 3));
            $this->flash(
                $this->t('macros.bulk_done', ['macro' => $macro->title, 'done' => $result['done'], 'skipped' => count($result['skipped'])])
                    . ($skipped !== [] ? ' ' . implode(' · ', $skipped) : ''),
                $result['done'] > 0 ? 'success' : 'error',
            );
            return $this->safeRedirect($return, $this->url('home'));
        }
        $this->assertThreadAction($visitor, $threads, $action);
        if (in_array($action, self::THREAD_STEPS, true)) {
            return $this->redirectTo('mod.threads.confirm', ['action' => $action], ['ids' => implode(',', $ids), 'return' => $return]);
        }
        if (!in_array($action, BulkModeration::SIMPLE_THREAD_ACTIONS, true)) {
            throw new ForbiddenException();
        }
        $this->report('moderation.bulk_threads_done', $this->bulk->threads($visitor, $ids, $action));
        return $this->safeRedirect($return, $this->url('home'));
    }

    #[Get('/threads/{action:alpha}', name: 'threads.confirm')]
    public function confirmThreads(Request $request, Visitor $visitor, string $action): Response
    {
        if (!in_array($action, self::THREAD_STEPS, true)) {
            $this->notFound();
        }
        $threads = $this->selectedThreads($visitor, $request->intList('ids'));
        if ($threads === []) {
            $this->notFound();
        }
        $this->assertThreadAction($visitor, $threads, $action);
        $nodeIds = array_values(array_unique(array_map(static fn (Thread $t): int => $t->nodeId, $threads)));
        $visible = array_values(array_filter($threads, static fn (Thread $t): bool => $t->state === ContentState::Visible));
        usort($visible, static fn (Thread $a, Thread $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        $forum = $this->nodes->find($threads[0]->nodeId);

        return $this->render('mod/bulk-threads', [
            'action' => $action,
            'threads' => $threads,
            'forumTitles' => $this->forumTitles($nodeIds),
            // The options are posted to this same address, which carries the selection,
            // so a failed validation leads straight back here.
            'formAction' => $request->target(),
            'return' => $this->safeReturn($request->string('return')) ?: $this->url('forum', ['id' => $forum->id ?? 0, 'slug' => $forum->slug ?? '']),
            'forums' => $action === 'move' ? $this->forums($visitor) : [],
            'mergeDefault' => $visible[0]->id ?? 0,
            'canTell' => array_any($threads, static fn (Thread $t): bool => $t->userId !== 0 && $t->userId !== $visitor->id),
            'canHardDelete' => array_any($nodeIds, fn (int $nodeId): bool => $this->policy->canHardDelete($visitor, $nodeId)),
        ]);
    }

    #[Post('/threads/{action:alpha}')]
    public function applyThreads(Request $request, Visitor $visitor, string $action): Response
    {
        $threads = $this->selectedThreads($visitor, $request->intList('ids'));
        if ($threads === [] || !in_array($action, self::THREAD_STEPS, true)) {
            $this->notFound();
        }
        $this->assertThreadAction($visitor, $threads, $action);
        $ids = array_map(static fn (Thread $t): int => $t->id, $threads);
        $return = $request->string('return');
        switch ($action) {
            case 'delete':
                $this->report('moderation.bulk_threads_done', $this->bulk->threads(
                    $visitor,
                    $ids,
                    'delete',
                    $request->bool('hard'),
                    mb_substr($request->string('reason'), 0, AuthorNotices::REASON_MAX),
                    tellAuthors: $request->bool('tell_author'),
                ));
                return $this->safeRedirect($return, $this->url('home'));
            case 'move':
                $node = $this->nodes->find($request->int('node_id'));
                if ($node === null || $node->type !== NodeType::Forum) {
                    throw new ValidationException(['node_id' => $this->t('moderation.error_forum')]);
                }
                $this->report('moderation.bulk_threads_done', $this->bulk->threads($visitor, $ids, 'move', target: $node));
                return $this->safeRedirect($return, $this->url('home'));
            case 'merge':
                $choice = $request->string('target');
                $target = $choice === 'other'
                    ? $this->locator->find($visitor, $request->string('target_url'), (string) $request->uri->getHost())
                    : array_find($threads, static fn (Thread $t): bool => (string) $t->id === $choice);
                if ($target === null) {
                    throw new ValidationException($choice === 'other'
                        ? ['target_url' => $this->t('moderation.error_thread_not_found')]
                        : ['target' => $this->t('moderation.error_merge_choose')]);
                }
                $merged = $this->mover->mergeThreads($visitor, $target, $threads);
                $this->flash($this->t('moderation.merged', ['count' => $merged]));
                return $this->redirectTo('thread', ['id' => $target->id, 'slug' => $target->slug()]);
            default:
                $this->notFound();
        }
    }

    #[Post('/posts', name: 'posts')]
    public function posts(Request $request, Visitor $visitor): Response
    {
        $thread = $this->viewableThread($visitor, $request->int('thread'));
        $ids = $request->intList('ids');
        $action = $request->string('action');
        $return = $request->string('return');
        $fallback = $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
        if ($ids === [] || $action === '') {
            $this->flash($this->t($ids === [] ? 'moderation.nothing_selected' : 'moderation.choose_action'), 'error');
            return $this->safeRedirect($return, $fallback);
        }
        $this->assertPostAction($visitor, $thread, $action);
        if (in_array($action, self::POST_STEPS, true)) {
            return $this->redirectTo('mod.posts.confirm', ['action' => $action], ['thread' => $thread->id, 'ids' => implode(',', $ids), 'return' => $return]);
        }
        if (!in_array($action, BulkModeration::SIMPLE_POST_ACTIONS, true)) {
            throw new ForbiddenException();
        }
        $this->report('moderation.bulk_posts_done', $this->bulk->posts($visitor, $thread, $ids, $action));
        return $this->safeRedirect($return, $fallback);
    }

    #[Get('/posts/{action:alpha}', name: 'posts.confirm')]
    public function confirmPosts(Request $request, Visitor $visitor, string $action): Response
    {
        if (!in_array($action, self::POST_STEPS, true)) {
            $this->notFound();
        }
        $thread = $this->viewableThread($visitor, $request->int('thread'));
        $this->assertPostAction($visitor, $thread, $action);
        $posts = $this->selectedPosts($visitor, $thread, $request->intList('ids'));
        if ($posts === []) {
            $this->notFound();
        }
        $node = $this->nodes->find($thread->nodeId);

        return $this->render('mod/bulk-posts', [
            'action' => $action,
            'thread' => $thread,
            'posts' => $posts,
            'authors' => $this->users->summaries(array_map(static fn (ForumPost $p): int => $p->userId, $posts)),
            'formAction' => $request->target(),
            'return' => $this->safeReturn($request->string('return')) ?: $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()]),
            'forums' => $action === 'move' ? $this->forums($visitor) : [],
            'currentForum' => $node->id ?? 0,
            'includesFirst' => array_any($posts, static fn (ForumPost $p): bool => $p->id === $thread->firstPostId),
            'canTell' => array_any($posts, static fn (ForumPost $p): bool => $p->userId !== 0 && $p->userId !== $visitor->id),
            'canHardDelete' => $this->policy->canHardDelete($visitor, $thread->nodeId),
        ]);
    }

    #[Post('/posts/{action:alpha}')]
    public function applyPosts(Request $request, Visitor $visitor, string $action): Response
    {
        $thread = $this->viewableThread($visitor, $request->int('thread'));
        $this->assertPostAction($visitor, $thread, $action);
        $ids = $request->intList('ids');
        switch ($action) {
            case 'delete':
                $this->report('moderation.bulk_posts_done', $this->bulk->posts(
                    $visitor,
                    $thread,
                    $ids,
                    'delete',
                    $request->bool('hard'),
                    mb_substr($request->string('reason'), 0, AuthorNotices::REASON_MAX),
                    tellAuthors: $request->bool('tell_author'),
                ));
                return $this->safeRedirect($request->string('return'), $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()]));
            case 'move':
                if ($request->string('destination') === 'existing') {
                    $target = $this->locator->find($visitor, $request->string('target_url'), (string) $request->uri->getHost())
                        ?? throw new ValidationException(['target_url' => $this->t('moderation.error_thread_not_found')]);
                    $moved = $this->mover->movePosts($visitor, $thread, $ids, $target);
                    $this->flash($this->t('moderation.posts_moved', ['count' => count($moved)]));
                    return $this->redirectTo('post', ['id' => $moved[0]]);
                }
                $node = $this->nodes->find($request->int('node_id'));
                if ($node === null) {
                    throw new ValidationException(['node_id' => $this->t('moderation.error_forum')]);
                }
                $new = $this->mover->splitPosts($visitor, $thread, $ids, $node, $request->string('title'));
                $this->flash($this->t('moderation.thread_split'));
                return $this->redirectTo('thread', ['id' => $new->id, 'slug' => $new->slug()]);
            default:
                $this->notFound();
        }
    }

    /**
     * Members without the moderation right get a plain refusal; each thread is
     * still checked on its own when the action is applied.
     *
     * @param list<Thread> $threads
     */
    private function assertThreadAction(Visitor $visitor, array $threads, string $action): void
    {
        if (!array_any($threads, fn (Thread $t): bool => in_array($action, $this->policy->bulkThreadActions($visitor, $t->nodeId), true))) {
            throw new ForbiddenException();
        }
    }

    private function assertPostAction(Visitor $visitor, Thread $thread, string $action): void
    {
        if (!in_array($action, $this->policy->bulkPostActions($visitor, $thread->nodeId), true)) {
            throw new ForbiddenException();
        }
    }

    /**
     * @param array{done: int, skipped: int} $result
     */
    private function report(string $key, array $result): void
    {
        $this->flash($this->t($key, $result), $result['done'] > 0 ? 'success' : 'error');
    }

    /**
     * @param list<int> $ids
     * @return list<Thread>
     */
    private function selectedThreads(Visitor $visitor, array $ids): array
    {
        $threads = $this->threads->findMany(array_slice($ids, 0, BulkModeration::MAX_ITEMS));
        return array_values(array_filter($threads, fn (Thread $t): bool => $this->policy->canViewThread($visitor, $t)));
    }

    /**
     * @param list<int> $ids
     * @return list<ForumPost> oldest first
     */
    private function selectedPosts(Visitor $visitor, Thread $thread, array $ids): array
    {
        $posts = [];
        foreach (array_slice($ids, 0, BulkModeration::MAX_ITEMS) as $id) {
            $post = $this->posts->find($id);
            if ($post !== null && $post->threadId === $thread->id && $this->policy->canViewPost($visitor, $post, $thread)) {
                $posts[] = $post;
            }
        }
        usort($posts, static fn (ForumPost $a, ForumPost $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        return $posts;
    }

    private function viewableThread(Visitor $visitor, int $id): Thread
    {
        $thread = $this->threads->find($id);
        if ($thread === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        return $thread;
    }

    /**
     * @param list<int> $nodeIds
     * @return array<int, string>
     */
    private function forumTitles(array $nodeIds): array
    {
        $titles = [];
        foreach ($nodeIds as $nodeId) {
            $titles[$nodeId] = $this->nodes->find($nodeId)->title ?? '';
        }
        return $titles;
    }

    /**
     * Forums to move into, with their categories for orientation.
     *
     * @return list<array{node: Node, depth: int, allowed: bool}>
     */
    private function forums(Visitor $visitor): array
    {
        return array_map(
            fn (array $entry): array => $entry + ['allowed' => $entry['node']->type === NodeType::Forum && $this->policy->canMoveContent($visitor, $entry['node']->id)],
            $this->nodes->tree()->visibleTo($visitor->permissions)->flatten(),
        );
    }
}
