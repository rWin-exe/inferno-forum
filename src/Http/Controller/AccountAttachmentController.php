<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\Attachment;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\Visitor;
use Inferno\Conversation\ConversationService;
use Inferno\Conversation\ParticipantState;
use Inferno\Forum\ContentState;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * A member's own uploads: what they are, how much space they take, and where
 * each is used. Files that are not in a post yet can be removed here, those in
 * posts while the member may edit the post, and those in private messages.
 */
#[RouteGroup(prefix: '/account/attachments', name: 'account.attachments', middleware: [RequireMember::class])]
final class AccountAttachmentController extends Controller
{
    private const int PER_PAGE = 40;

    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly ForumPolicy $policy,
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly PostingService $posting,
        private readonly ConversationService $conversations,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $page = $request->page();
        $usage = $this->attachments->usage($user->id);
        $rows = $this->attachments->forUser($user->id, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        // Files in posts the member may still edit can be taken out of them.
        $posts = $this->posts->findMany(array_values(array_unique(array_filter(array_map(static fn (array $row): int => (int) ($row['post_id'] ?? 0), $rows)))));
        $threads = [];
        foreach ($this->threads->findMany(array_values(array_unique(array_map(static fn (ForumPost $post): int => $post->threadId, $posts)))) as $thread) {
            $threads[$thread->id] = $thread;
        }
        $entries = [];
        foreach ($rows as $row) {
            $pending = (int) $row['content_id'] === 0;
            $available = !$pending && $this->isAvailable($visitor, $row);
            $post = $posts[(int) ($row['post_id'] ?? 0)] ?? null;
            $thread = $post !== null ? ($threads[$post->threadId] ?? null) : null;
            $file = Attachment::fromRow($row);
            // In a conversation the member may have left since.
            $private = $file->contentId > 0 && $file->contentType === ConversationService::CONTENT_TYPE;
            $takesPart = $private && $row['participant_state'] === ParticipantState::Active->value;
            $entries[] = [
                'file' => $file,
                'pending' => $pending,
                // Waiting in a thread scheduled for later.
                'scheduled' => $pending && (int) ($row['scheduled_id'] ?? 0) > 0,
                'draft' => $pending && ($row['draft_key'] ?? '') !== '',
                'post_id' => (int) ($row['post_id'] ?? 0),
                'thread_title' => (string) ($row['thread_title'] ?? ''),
                'private' => $private,
                'message_id' => $takesPart ? $file->contentId : 0,
                'conversation_title' => $takesPart ? (string) $row['conversation_title'] : '',
                'available' => $available,
                // The same rule as opening the file itself.
                'viewable' => $pending || $takesPart || ($available && $visitor->can(Permission::ViewAttachments, (int) $row['node_id'])),
                'removable' => $private
                    ? $this->conversations->canRemoveFile($visitor, $file)
                    : $available && $post !== null && $thread !== null && $this->policy->canEditPost($visitor, $post, $thread),
            ];
        }

        return $this->render('account/attachments', [
            'user' => $user,
            'section' => 'attachments',
            'entries' => $entries,
            'usage' => $usage,
            // Bytes the member may keep; 0 for no limit.
            'quota' => $this->attachments->quota($user->id),
            'page' => $page,
            'pages' => max(1, (int) ceil($usage['count'] / self::PER_PAGE)),
        ]);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        $attachment = $this->attachments->find($id);
        // Only the uploader's own files.
        if ($attachment === null || $attachment->userId !== $visitor->id) {
            $this->notFound();
        }
        if ($attachment->contentId === 0) {
            $this->attachments->delete($attachment);
        } elseif ($attachment->contentType === ConversationService::CONTENT_TYPE) {
            if (!$this->conversations->canRemoveFile($visitor, $attachment)) {
                throw new ForbiddenException($this->t('attachments.reported'));
            }
            $this->conversations->removeFile($attachment);
        } else {
            // A file in a post: only while the member may still edit that post.
            $post = $attachment->contentType === 'post' ? $this->posts->find($attachment->contentId) : null;
            $thread = $post !== null ? $this->threads->find($post->threadId) : null;
            if ($post === null || $thread === null || !$this->policy->canEditPost($visitor, $post, $thread)) {
                $this->notFound();
            }
            $this->posting->removeAttachment($post, $attachment);
        }
        $this->flash($this->t('attachments.deleted', ['name' => $attachment->filename]));
        return $this->redirectTo('account.attachments', [], $request->page() > 1 ? ['page' => $request->page()] : []);
    }

    /**
     * Whether the member may still read the post a file is in (a post moved to
     * a forum they cannot see, or deleted, is not named).
     *
     * @param array<string, scalar|null> $row
     */
    private function isAvailable(Visitor $visitor, array $row): bool
    {
        if ((int) ($row['thread_id'] ?? 0) === 0) {
            return false;
        }
        $nodeId = (int) $row['node_id'];
        $states = array_map(static fn (ContentState $s): string => $s->value, $this->policy->visibleStates($visitor, $nodeId));
        $ownModerated = $row['post_state'] === ContentState::Moderated->value && (int) $row['post_user_id'] === $visitor->id;
        return $visitor->can(Permission::ViewNode, $nodeId)
            && $visitor->can(Permission::ViewThreads, $nodeId)
            && $this->policy->readsThread($visitor, $nodeId, (int) $row['thread_user_id'])
            && in_array($row['thread_state'], $states, true)
            && (in_array($row['post_state'], $states, true) || $ownModerated);
    }
}
