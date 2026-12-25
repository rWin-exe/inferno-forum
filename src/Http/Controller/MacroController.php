<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Response;
use Inferno\Moderation\Macro;
use Inferno\Moderation\MacroPresenter;
use Inferno\Moderation\Macros;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;

use function Inferno\View\thread_crumbs;

/** Running a moderation macro on one thread, from the thread's menu. */
final class MacroController extends Controller
{
    public function __construct(
        private readonly Macros $macros,
        private readonly MacroPresenter $presenter,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/threads/{id:int}/macros', name: 'thread.macros', middleware: [RequireMember::class])]
    public function index(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $offered = $this->macros->offeredTo($visitor, $node->id);
        if ($offered === []) {
            throw new ForbiddenException();
        }
        return $this->render('thread/macros', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'macros' => array_map(fn (Macro $macro): array => ['macro' => $macro, 'steps' => $this->presenter->steps($macro->steps)], $offered),
        ]);
    }

    #[Post('/threads/{id:int}/macros/{macro:int}', name: 'thread.macro.run', middleware: [RequireMember::class])]
    public function run(Visitor $visitor, int $id, int $macro): Response
    {
        [$thread] = $this->load($visitor, $id);
        $chosen = $this->macros->find($macro) ?? $this->notFound();
        $reason = $this->macros->run($visitor, $chosen, $thread);
        if ($reason === null) {
            $this->flash($this->t('macros.ran', ['macro' => $chosen->title]));
        } else {
            $this->flash($this->t('macros.not_run', ['macro' => $chosen->title, 'reason' => $reason]), 'error');
        }
        $after = $this->threads->find($thread->id) ?? $thread;
        return $this->redirectTo('thread', ['id' => $after->id, 'slug' => $after->slug()]);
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
        if (!$this->policy->canModerate($visitor, $node->id)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
