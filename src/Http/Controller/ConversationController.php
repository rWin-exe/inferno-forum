<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Attachment\EditorFiles;
use Inferno\Auth\Visitor;
use Inferno\Conversation\Conversation;
use Inferno\Conversation\ConversationFolder;
use Inferno\Conversation\ConversationFolders;
use Inferno\Conversation\ConversationService;
use Inferno\Conversation\Message;
use Inferno\Formatter\Formatter;
use Inferno\Forum\DraftService;
use Inferno\Forum\ForumPolicy;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Link\LinkCards;
use Inferno\Permission\Permission;
use Inferno\Report\ReportService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Validation\Field;
use Inferno\View\Engine;
use Time\Duration;

/**
 * Private conversations. Every route requires a signed-in member, and a
 * conversation only exists for its active participants: everyone else,
 * staff included, gets a 404.
 */
#[RouteGroup(prefix: '/conversations', middleware: [RequireMember::class])]
final class ConversationController extends Controller
{
    private const int PER_PAGE = 20;
    private const string NEW_DRAFT = 'conversation-new:0';

    public function __construct(
        private readonly ConversationService $conversations,
        private readonly ConversationFolders $folders,
        private readonly DraftService $drafts,
        private readonly ReportService $reports,
        private readonly ForumPolicy $policy,
        private readonly RateLimiter $limiter,
        private readonly Settings $settings,
        private readonly LinkCards $cards,
        private readonly EditorFiles $editorFiles,
        private readonly Engine $view,
    ) {
    }

    #[Get('', name: 'conversations')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $page = $request->page();
        $filter = match ($request->string('filter')) {
            'unread' => 'unread',
            'starred' => 'starred',
            default => 'all',
        };
        $folders = $this->folders->all($visitor->id);
        $folderId = $filter === 'all' ? $request->int('folder') : 0;
        if ($folderId !== 0 && !array_any($folders, static fn (ConversationFolder $folder): bool => $folder->id === $folderId)) {
            return $this->redirectTo('conversations');
        }
        // Who has folders finds in the inbox what is in none of them; unread and starred ones come from everywhere.
        $result = $this->conversations->listFor($visitor->id, $page, self::PER_PAGE, $filter, $filter === 'all' && $folders !== [] ? $folderId : null);
        $pages = max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            return $this->redirectTo('conversations', [], ['filter' => $filter === 'all' ? null : $filter, 'folder' => $folderId > 0 ? $folderId : null, 'page' => $pages > 1 ? $pages : null]);
        }
        return $this->render('conversations/index', [
            'conversations' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => $pages,
            'filter' => $filter,
            'folders' => $folders,
            'folderId' => $folderId,
            'returnUrl' => $request->target(),
            'canStart' => $visitor->can(Permission::StartConversations),
        ]);
    }

    #[Get('/add', name: 'conversation.create')]
    public function createForm(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::StartConversations);
        $draft = $this->drafts->get($visitor->id, self::NEW_DRAFT);
        return $this->render('conversations/create', [
            'recipients' => mb_substr($request->string('to'), 0, 500),
            'draft' => $draft,
            'files' => $this->editorFiles->forText($visitor->id, 'cn' . $visitor->id, $this->conversations->mayAttach($visitor), $draft['attachment_key'] ?? ''),
            'maxRecipients' => ConversationService::MAX_PARTICIPANTS - 1,
        ]);
    }

    #[Post('/add')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $input = $this->validate($request, [
            'recipients' => Field::text()->required()->max(1000),
            'title' => Field::text()->required()->max(150),
            'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
            'attachment_key' => Field::text()->max(64)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
        ]);
        $id = $this->conversations->start($visitor, self::names($input->string('recipients')), $input->string('title'), $input->string('message'), $input->string('attachment_key'));
        $this->drafts->delete($visitor->id, self::NEW_DRAFT);
        $this->flash($this->t('conversations.started'));
        return $this->redirectTo('conversation', ['id' => $id]);
    }

    #[Get('/{id:int}', name: 'conversation')]
    public function show(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $perPage = $this->settings->int(Setting::PostsPerPage);
        $pages = $conversation->pageCount($perPage);
        $page = $request->page();
        if ($page > $pages) {
            return $this->redirectTo('conversation', ['id' => $id], ['page' => $pages > 1 ? $pages : null]);
        }

        $messages = $this->withCards($visitor, $this->conversations->messages($conversation, $page, $perPage));
        $seenUpTo = $messages === [] ? 0 : max(array_map(static fn (Message $m): int => $m->createdAt, $messages));
        if ($this->conversations->markRead($conversation, $visitor->id, $seenUpTo)) {
            // The header badge was loaded with the member before this request changed it.
            $this->view->share('conversationsUnread', $this->conversations->unreadCount($visitor->id));
        }
        $draft = $this->drafts->get($visitor->id, 'conversation:' . $conversation->id);
        return $this->render('conversations/view', [
            'conversation' => $conversation,
            'messages' => $messages,
            'attachments' => $this->conversations->files($messages),
            'page' => $page,
            'pages' => $pages,
            'firstPosition' => ($page - 1) * $perPage,
            'canReply' => $this->conversations->canReply($visitor, $conversation),
            'canInvite' => $this->conversations->canInvite($visitor, $conversation),
            'isStarter' => $conversation->isStarter($visitor->id),
            'canReport' => $visitor->can(Permission::Report),
            'draft' => $draft,
            'files' => $this->editorFiles->forText($visitor->id, 'c' . $visitor->id . '-' . $conversation->id, $this->conversations->mayAttach($visitor), $draft['attachment_key'] ?? ''),
            'lastMessageId' => $messages === [] ? 0 : max(array_map(static fn (Message $m): int => $m->id, $messages)),
            'maxRecipients' => ConversationService::MAX_PARTICIPANTS - count($conversation->activeParticipants),
            'folders' => $this->folders->all($visitor->id),
            'maxFolders' => ConversationFolders::MAX,
            'folderTitleLength' => ConversationFolders::TITLE_LENGTH,
        ]);
    }

    #[Get('/{id:int}/unread', name: 'conversation.unread')]
    public function unread(Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        return $this->redirectTo('conversation.message', ['id' => $this->conversations->firstUnreadMessageId($conversation)]);
    }

    #[Post('/{id:int}/reply', name: 'conversation.reply')]
    public function reply(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        try {
            $input = $this->validate($request, [
                'message' => Field::textarea()->required()->max($this->settings->int(Setting::MaxMessageLength)),
                'attachment_key' => Field::text()->max(64)->pattern('/^[a-z0-9-]*$/', 'validation.invalid'),
            ]);
            $message = $this->conversations->reply($visitor, $conversation, $input->string('message'), $input->string('attachment_key'));
        } catch (ValidationException $e) {
            // The reply box is below the messages: without JavaScript, that is where the page opens.
            throw $e->at('reply');
        }
        $this->drafts->delete($visitor->id, 'conversation:' . $conversation->id);

        if ($request->wantsJson()) {
            $url = $this->url('conversation.message', ['id' => $message->id]);
            $sent = $this->t('conversations.reply_posted');
            // Everything after the page's last message comes along, also what others wrote meanwhile.
            $messages = $request->bool('last_page') ? $this->conversations->newerThan($conversation, max(0, $request->int('after')), 50) : [];
            if (!array_any($messages, static fn (Message $m): bool => $m->id === $message->id)) {
                // Written on an earlier page, or too much arrived meanwhile: the message is shown where it is.
                $this->flash($sent);
                return $this->json(['post_id' => $message->id, 'moderated' => false, 'message' => $sent, 'redirect' => $url, 'url' => $url]);
            }
            return $this->json(['post_id' => $message->id, 'moderated' => false, 'message' => $sent, 'url' => $url, ...$this->shown($visitor, $conversation, $messages)]);
        }
        $this->flash($this->t('conversations.reply_posted'));
        return $this->redirectTo('conversation.message', ['id' => $message->id]);
    }

    /**
     * Messages that arrived since the page was loaded (live updates): how
     * many, and with "render" the messages themselves, which are read then.
     */
    #[Get('/{id:int}/updates', name: 'conversation.updates')]
    public function updates(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $after = max(0, $request->int('after'));
        // Most of the time nothing is new: that costs no further query.
        $messages = $conversation->lastMessageId > $after ? $this->conversations->newerThan($conversation, $after, 20) : [];
        if ($request->bool('render') && $messages !== []) {
            return $this->json(['count' => count($messages), ...$this->shown($visitor, $conversation, $messages)]);
        }
        return $this->json(['count' => count($messages)]);
    }

    #[Post('/{id:int}/invite', name: 'conversation.invite')]
    public function invite(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $input = $this->validate($request, ['recipients' => Field::text()->required()->max(1000)]);
        $count = $this->conversations->invite($visitor, $conversation, self::names($input->string('recipients')));
        $this->flash($this->t('conversations.invited', ['count' => $count]));
        return $this->redirectTo('conversation', ['id' => $conversation->id]);
    }

    #[Post('/{id:int}/leave', name: 'conversation.leave')]
    public function leave(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $this->conversations->leave($conversation, $visitor->id, ignoreFuture: $request->string('mode') === 'ignore');
        $this->flash($this->t('conversations.left'));
        return $this->redirectTo('conversations');
    }

    #[Post('/{id:int}/status', name: 'conversation.status')]
    public function status(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $this->conversations->setOpen($visitor, $conversation, $request->string('status') === 'open');
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('conversation', ['id' => $conversation->id]);
    }

    #[Post('/{id:int}/star', name: 'conversation.star')]
    public function star(Request $request, Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $starred = $request->bool('starred');
        $this->conversations->setStarred($conversation, $visitor->id, $starred);
        $message = $this->t($starred ? 'conversations.starred_added' : 'conversations.starred_removed');
        if ($request->wantsJson()) {
            return $this->json(['starred' => $starred, 'message' => $message]);
        }
        $this->flash($message);
        return $this->safeRedirect($request->string('return'), $this->url('conversation', ['id' => $conversation->id]));
    }

    #[Post('/{id:int}/mark-unread', name: 'conversation.mark-unread')]
    public function markUnread(Visitor $visitor, int $id): Response
    {
        $conversation = $this->load($visitor, $id);
        $this->conversations->markUnread($conversation, $visitor->id);
        $this->flash($this->t('conversations.marked_unread'));
        return $this->redirectTo('conversations');
    }

    /**
     * Permalink: resolves to the page holding the message.
     */
    #[Get('/messages/{id:int}', name: 'conversation.message')]
    public function message(Visitor $visitor, int $id): Response
    {
        [$message, $conversation] = $this->loadMessage($visitor, $id);
        $perPage = $this->settings->int(Setting::PostsPerPage);
        $page = intdiv($this->conversations->position($message), max(1, $perPage)) + 1;
        return $this->redirectTo('conversation', ['id' => $conversation->id], ['page' => $page > 1 ? $page : null], 'message-' . $message->id);
    }

    #[Get('/messages/{id:int}/quote', name: 'conversation.message.quote')]
    public function quote(Visitor $visitor, int $id): Response
    {
        [$message] = $this->loadMessage($visitor, $id);
        return $this->json(['markdown' => Formatter::quote($message->message, $message->username, 0)]);
    }

    #[Get('/messages/{id:int}/report', name: 'conversation.message.report')]
    public function reportForm(Visitor $visitor, int $id): Response
    {
        [$message, $conversation] = $this->loadMessage($visitor, $id);
        $this->assertCanReport($visitor, $message);
        return $this->render('conversations/report', ['message' => $message, 'conversation' => $conversation]);
    }

    #[Post('/messages/{id:int}/report')]
    public function report(Request $request, Visitor $visitor, int $id): Response
    {
        [$message, $conversation] = $this->loadMessage($visitor, $id);
        $this->assertCanReport($visitor, $message);
        $input = $this->validate($request, ['reason' => Field::textarea()->required()->min(5)->max(2000)]);
        $wait = $this->limiter->hit(RateLimiter::bucket('report', (string) $visitor->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $this->reports->reportConversationMessage($visitor, $message, $conversation, $input->string('reason'));
        $this->flash($this->t('moderation.report_received'));
        return $this->redirectTo('conversation.message', ['id' => $message->id]);
    }

    /**
     * @return list<string>
     */
    private static function names(string $list): array
    {
        return array_values(array_filter(array_map(mb_trim(...), explode(',', $list)), static fn (string $n): bool => $n !== ''));
    }

    private function load(Visitor $visitor, int $id): Conversation
    {
        $conversation = $this->conversations->find($id, $visitor->id);
        if ($conversation === null || !$conversation->isActiveParticipant) {
            $this->notFound();
        }
        return $conversation;
    }

    /**
     * @return array{0: Message, 1: Conversation}
     */
    private function loadMessage(Visitor $visitor, int $id): array
    {
        $message = $this->conversations->findMessage($id) ?? $this->notFound();
        return [$message, $this->load($visitor, $message->conversationId)];
    }

    private function assertCanReport(Visitor $visitor, Message $message): void
    {
        if (!$this->policy->canReport($visitor, $message->userId)) {
            throw new ForbiddenException();
        }
    }

    /**
     * Messages for the end of a page that is open already. They are on the
     * member's screen then, so they count as read.
     *
     * @param list<Message> $messages at least one
     * @return array{html: string, last_id: int, unread: int}
     */
    private function shown(Visitor $visitor, Conversation $before, array $messages): array
    {
        $conversation = $this->conversations->find($before->id, $visitor->id) ?? $before;
        $this->conversations->markRead($conversation, $visitor->id, max([0, ...array_map(static fn (Message $m): int => $m->createdAt, $messages)]));
        $position = $messages === [] ? 0 : $this->conversations->position($messages[0]);
        $context = [
            'conversation' => $conversation,
            'attachments' => $this->conversations->files($messages),
            'canReply' => $this->conversations->canReply($visitor, $conversation),
            'canReport' => $visitor->can(Permission::Report),
            'isNew' => true,
        ];
        $html = '';
        foreach ($this->withCards($visitor, $messages) as $index => $message) {
            $html .= $this->view->render('conversations/_message', ['message' => $message, 'position' => $position + $index, ...$context]);
        }
        return [
            'html' => $html,
            'last_id' => max([0, ...array_map(static fn (Message $m): int => $m->id, $messages)]),
            'unread' => $this->conversations->unreadCount($visitor->id),
        ];
    }

    /**
     * Messages with cards for links to the board. Links to other sites stay
     * as they are here: the board tells nobody what is written in private.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    private function withCards(Visitor $visitor, array $messages): array
    {
        $texts = [];
        foreach ($messages as $message) {
            $texts[$message->id] = $message->html()->html;
        }
        $filled = $this->cards->fill($visitor, $texts, null);
        return array_map(static fn (Message $m): Message => $m->shownAs($filled[$m->id] ?? $texts[$m->id]), $messages);
    }
}
