<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\ThreadType;
use Inferno\Forum\ThreadTypes;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Validation\Field;

use function Inferno\View\thread_crumbs;

/** Turning a thread into another kind: a discussion into a question, for example. */
final class ThreadTypeController extends Controller
{
    public function __construct(
        private readonly ThreadTypes $types,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/threads/{id:int}/type', name: 'thread.type', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        return $this->render('thread/type', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'types' => ThreadType::cases(),
        ]);
    }

    #[Post('/threads/{id:int}/type', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $input = $this->validate($request, [
            'type' => Field::choice(array_map(static fn (ThreadType $t): string => $t->value, ThreadType::cases()))->required(),
        ]);
        $this->types->change($visitor, $thread, ThreadType::from($input->string('type')));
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
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$this->policy->canChangeThreadType($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
