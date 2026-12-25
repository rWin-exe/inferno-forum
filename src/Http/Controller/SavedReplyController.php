<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\SavedReplies;
use Inferno\Moderation\SavedReply;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Validation\Field;

/**
 * Saved replies: the team's texts for replies, each moderator's own and the
 * shared ones, and filling one in for a thread.
 */
final class SavedReplyController extends Controller
{
    public function __construct(
        private readonly SavedReplies $replies,
        private readonly NodeRepository $nodes,
        private readonly ThreadRepository $threads,
        private readonly ForumPolicy $policy,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('/mod/saved-replies', name: 'mod.saved-replies', middleware: [RequireMember::class])]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->form($visitor, null);
    }

    #[Post('/mod/saved-replies', middleware: [RequireMember::class])]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->authorize($visitor);
        $input = $this->input($request, $visitor);
        $id = $this->replies->save($visitor, null, $input['title'], $input['message'], $input['shared'], $input['node_ids']);
        if ($input['shared']) {
            $this->log->record($visitor, 'saved_reply_create', 'saved_reply', $id, label: $input['title']);
        }
        $this->flash($this->t('saved_replies.saved'));
        return $this->redirectTo('mod.saved-replies');
    }

    #[Get('/mod/saved-replies/{id:int}/edit', name: 'mod.saved-replies.edit', middleware: [RequireMember::class])]
    public function edit(Visitor $visitor, int $id): Response
    {
        return $this->form($visitor, $this->manageable($visitor, $id));
    }

    #[Post('/mod/saved-replies/{id:int}/edit', middleware: [RequireMember::class])]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $reply = $this->manageable($visitor, $id);
        $input = $this->input($request, $visitor);
        $this->replies->save($visitor, $reply, $input['title'], $input['message'], $input['shared'], $input['node_ids']);
        // What the team shares is on record; what moderators keep for themselves is theirs,
        // so sharing a reply or taking it back does not record its text before or after.
        if ($reply->isShared && $input['shared']) {
            $this->log->record($visitor, 'saved_reply_update', 'saved_reply', $reply->id, changes: Changes::between(
                ['title' => $reply->title, 'message' => $reply->message, 'forums' => $this->titles($reply->nodeIds)],
                ['title' => $input['title'], 'message' => $input['message'], 'forums' => $this->titles($input['node_ids'])],
            ), label: $input['title']);
        } elseif ($reply->isShared || $input['shared']) {
            $this->log->record(
                $visitor,
                'saved_reply_update',
                'saved_reply',
                $reply->id,
                changes: Changes::between(['shared' => $reply->isShared], ['shared' => $input['shared']]),
                label: $input['shared'] ? $input['title'] : $reply->title,
            );
        }
        $this->flash($this->t('saved_replies.saved'));
        return $this->redirectTo('mod.saved-replies');
    }

    #[Post('/mod/saved-replies/{id:int}/delete', name: 'mod.saved-replies.delete', middleware: [RequireMember::class])]
    public function delete(Visitor $visitor, int $id): Response
    {
        $reply = $this->manageable($visitor, $id);
        $this->replies->delete($reply);
        if ($reply->isShared) {
            $this->log->record($visitor, 'saved_reply_delete', 'saved_reply', $reply->id, label: $reply->title);
        }
        $this->flash($this->t('saved_replies.deleted'));
        return $this->redirectTo('mod.saved-replies');
    }

    /** The reply's text for a thread, with its placeholders filled in, for the editor to insert. */
    #[Get('/threads/{id:int}/saved-replies/{reply:int}', name: 'thread.saved-reply', middleware: [RequireMember::class])]
    public function text(Visitor $visitor, int $id, int $reply): Response
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        $saved = $this->replies->find($reply);
        if ($thread === null || $node === null || $saved === null || !$this->policy->canViewThread($visitor, $thread)
            || !$this->replies->canUse($visitor, $saved) || !$saved->isOfferedIn($node->id)) {
            $this->notFound();
        }
        return $this->json(['text' => $this->replies->textFor($visitor, $saved, $thread, $node)]);
    }

    /**
     * @param list<int> $nodeIds
     * @return list<string>
     */
    private function titles(array $nodeIds): array
    {
        return array_values(array_filter(array_map(fn (int $id): string => $this->nodes->find($id)->title ?? '', $nodeIds)));
    }

    private function authorize(Visitor $visitor): void
    {
        if (!$this->replies->mayUse($visitor)) {
            throw new ForbiddenException();
        }
    }

    private function manageable(Visitor $visitor, int $id): SavedReply
    {
        $this->authorize($visitor);
        $reply = $this->replies->find($id);
        if ($reply === null || !$this->replies->canUse($visitor, $reply)) {
            $this->notFound();
        }
        if (!$this->replies->canManage($visitor, $reply)) {
            throw new ForbiddenException();
        }
        return $reply;
    }

    private function form(Visitor $visitor, ?SavedReply $editing): Response
    {
        $replies = $this->replies->forVisitor($visitor);
        return $this->render('mod/saved-replies', [
            'own' => array_values(array_filter($replies, static fn (SavedReply $r): bool => !$r->isShared)),
            'shared' => array_values(array_filter($replies, static fn (SavedReply $r): bool => $r->isShared)),
            'editing' => $editing,
            'canShare' => $this->replies->mayShare($visitor),
            'forums' => $this->nodes->tree()->visibleTo($visitor->permissions)->flatten(),
            'forumTitles' => array_map(static fn (\Inferno\Forum\Node $n): string => $n->title, $this->nodes->tree()->all()),
            'maxLength' => SavedReplies::MAX_LENGTH,
        ]);
    }

    /**
     * @return array{title: string, message: string, shared: bool, node_ids: list<int>}
     */
    private function input(Request $request, Visitor $visitor): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(100),
            'message' => Field::textarea()->required()->max(SavedReplies::MAX_LENGTH),
            'shared' => Field::bool(),
            'node_ids' => Field::intList(),
        ]);
        return [
            'title' => $input->string('title'),
            'message' => $input->string('message'),
            'shared' => $input->bool('shared') && $this->replies->mayShare($visitor),
            'node_ids' => array_values(array_filter($input->ints('node_ids'), fn (int $id): bool => $this->nodes->find($id)?->type === NodeType::Forum)),
        ];
    }
}
