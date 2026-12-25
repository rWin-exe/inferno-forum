<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadLocator;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Validation\Field;

use function Inferno\View\absolute_route;
use function Inferno\View\compact_number;
use function Inferno\View\thread_crumbs;

/** Suggestions: members vote for them, and the team says what becomes of them. */
final class SuggestionController extends Controller
{
    public function __construct(
        private readonly SuggestionService $suggestions,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly ThreadLocator $locator,
    ) {
    }

    #[Post('/threads/{id:int}/vote', name: 'thread.vote', middleware: [RequireMember::class])]
    public function vote(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $back = $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
        try {
            $result = $this->suggestions->vote($visitor, $thread, $request->bool('support'));
        } catch (HttpException $e) {
            // Without JavaScript, the page they came from tells them, rather than an error page.
            if ($request->wantsJson() || $e->errorCode() !== 'vote_limit') {
                throw $e;
            }
            $this->flash($e->getMessage(), 'error');
            return $this->safeRedirect($request->string('return'), $back);
        }
        if ($request->wantsJson()) {
            return $this->json([
                ...$result,
                'count_text' => compact_number($result['count']),
                'unit' => $this->t('suggestions.votes_unit', ['count' => $result['count']]),
                'left_text' => $result['left'] === null ? '' : $this->t('suggestions.votes_left', ['left' => $result['left'], 'limit' => $node->voteLimit]),
            ]);
        }
        return $this->safeRedirect($request->string('return'), $back);
    }

    #[Get('/threads/{id:int}/suggestion', name: 'thread.suggestion', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->answerable($visitor, $id);
        $original = $thread->duplicateOf > 0 ? $this->threads->find($thread->duplicateOf) : null;
        return $this->render('thread/suggestion', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'statuses' => SuggestionStatus::cases(),
            'note' => $this->suggestions->answer($thread)?->string('note') ?? '',
            'maxNote' => SuggestionService::NOTE_MAX,
            'original' => $original !== null && $this->policy->canViewThread($visitor, $original)
                ? absolute_route('thread', ['id' => $original->id, 'slug' => $original->slug()])
                : '',
        ]);
    }

    #[Post('/threads/{id:int}/suggestion', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->answerable($visitor, $id);
        $input = $this->validate($request, [
            'status' => Field::choice(array_map(static fn (SuggestionStatus $s): string => $s->value, SuggestionStatus::cases()))->required(),
            'note' => Field::textarea()->max(SuggestionService::NOTE_MAX),
            'original' => Field::text()->max(500),
        ]);
        $status = SuggestionStatus::from($input->string('status'));
        $original = null;
        if ($status === SuggestionStatus::Duplicate) {
            $original = $this->locator->find($visitor, $input->string('original'), (string) $request->uri->getHost())
                ?? throw new ValidationException(['original' => $this->t('suggestions.error_original')], $input->all());
        }
        $this->suggestions->setStatus($visitor, $thread, $status, $input->string('note'), $original);
        $this->flash($this->t('suggestions.status_saved'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        return [$thread, $node];
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function answerable(Visitor $visitor, int $id): array
    {
        [$thread, $node] = $this->load($visitor, $id);
        if (!$this->policy->canSetSuggestionStatus($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
