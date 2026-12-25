<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\Article;
use Inferno\Forum\Articles;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PostRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Validation\Field;

use function Inferno\View\thread_crumbs;

/** The cover image and the teaser of an article, chosen by its author. */
final class ArticleController extends Controller
{
    public function __construct(
        private readonly Articles $articles,
        private readonly ThreadRepository $threads,
        private readonly PostRepository $posts,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/threads/{id:int}/article', name: 'thread.article', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $article = $this->articles->of([$thread], $visitor->permissions)[$thread->id] ?? $this->notFound();
        $images = $this->articles->images($thread);
        return $this->render('thread/article', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'article' => $article,
            'images' => $images,
            // An image removed since it was chosen can be chosen no longer: the first one stands in for it.
            'chosen' => $article->coverChoice === Article::NO_COVER || array_any($images, static fn ($image): bool => $image->id === $article->coverChoice)
                ? $article->coverChoice
                : Article::FIRST_IMAGE,
        ]);
    }

    #[Post('/threads/{id:int}/article', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $input = $this->validate($request, [
            'cover' => Field::int()->min(Article::NO_COVER)->default(Article::FIRST_IMAGE),
            'cover_alt' => Field::text()->max(Articles::ALT_LENGTH),
            'teaser' => Field::textarea()->max(Articles::TEASER_LENGTH),
        ]);
        $this->articles->describe($visitor, $thread, $input->int('cover'), $input->string('cover_alt'), $input->string('teaser'));
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$thread->isArticle() || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$this->policy->canDescribeArticle($visitor, $thread, $this->posts->find($thread->firstPostId))) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
