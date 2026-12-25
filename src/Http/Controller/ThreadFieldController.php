<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\Fields\ThreadFieldRepository;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\View\Runtime;

use function Inferno\View\thread_crumbs;

/** What a thread says to the fields of its forum, changed by its author or a moderator. */
final class ThreadFieldController extends Controller
{
    public function __construct(
        private readonly ThreadFieldRepository $fields,
        private readonly ThreadFieldValues $values,
        private readonly PostingService $posting,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/threads/{id:int}/fields', name: 'thread.fields', middleware: [RequireMember::class])]
    public function form(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        // The form starts with what the thread says; after an error, with what was sent.
        if (Runtime::oldInput('sent') === null) {
            Runtime::setOldInput(ThreadFieldValues::toInput($this->values->answers($thread->id)));
        }
        return $this->render('thread/fields', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'fields' => $this->fields->forNode($node->id),
        ]);
    }

    #[Post('/threads/{id:int}/fields', middleware: [RequireMember::class])]
    public function save(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $this->posting->changeAnswers($visitor, $thread, $this->values->sent($node, $request->body));
        $this->flash($this->t('thread_fields.changed'));
        return $this->redirectTo('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread) || $this->fields->forNode($node->id) === []) {
            $this->notFound();
        }
        if (!$this->policy->canEditTitle($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
