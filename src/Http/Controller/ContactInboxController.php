<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Contact\ContactMessage;
use Inferno\Contact\ContactService;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\UserRepository;
use Inferno\Validation\Field;

/**
 * The team's inbox of contact messages: reading, replying by e-mail, notes,
 * handing a message on, closing and deleting.
 */
#[RouteGroup(prefix: '/mod/contact', name: 'mod.contact.', middleware: [RequireMember::class])]
final class ContactInboxController extends Controller
{
    public function __construct(
        private readonly ContactService $contact,
        private readonly UserRepository $users,
        private readonly ModerationLog $log,
    ) {
    }

    #[Get('', name: 'index')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModHandleContact);
        $filter = in_array($request->string('filter'), ContactService::FILTERS, true) ? $request->string('filter') : 'open';
        $page = $request->page();
        $messages = $this->contact->list($visitor, $filter, 30, ($page - 1) * 30);
        return $this->render('mod/contact/index', [
            'filter' => $filter,
            'filters' => ContactService::FILTERS,
            'counts' => ['open' => $this->contact->count($visitor, 'open'), 'mine' => $this->contact->count($visitor, 'mine'), 'unassigned' => $this->contact->count($visitor, 'unassigned')],
            'messages' => $messages,
            'assignees' => $this->users->summaries(array_values(array_unique(array_filter(array_map(static fn (ContactMessage $m): int => $m->assignedUserId, $messages))))),
            'page' => $page,
            'pages' => max(1, (int) ceil($this->contact->count($visitor, $filter) / 30)),
        ]);
    }

    #[Get('/{id:int}', name: 'show')]
    public function show(Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $sender = $message->userId > 0 ? $this->users->find($message->userId) : null;
        return $this->render('mod/contact/show', [
            'message' => $message,
            'entries' => $this->contact->entries($id),
            'sender' => $sender,
            'others' => $this->contact->others($message),
            'showIp' => $message->ip !== '' && $visitor->canInAnyNode(Permission::ModViewIps),
            'assignee' => $message->assignedUserId === 0 ? null : ($this->users->summaries([$message->assignedUserId])[$message->assignedUserId] ?? null),
            'handlers' => $this->contact->handlers(),
            'replyMax' => ContactService::REPLY_MAX,
        ]);
    }

    #[Post('/{id:int}/reply', name: 'reply')]
    public function reply(Request $request, Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $input = $this->validate($request, ['reply' => Field::textarea()->required()->max(ContactService::REPLY_MAX)]);
        $close = $request->bool('close');
        $this->contact->reply($visitor, $message, $input->string('reply'), $close);
        $this->flash($this->t('contact.reply_sent', ['email' => $message->email]));
        return $close ? $this->redirectTo('mod.contact.index') : $this->redirectTo('mod.contact.show', ['id' => $id]);
    }

    #[Post('/{id:int}/note', name: 'note')]
    public function note(Request $request, Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $input = $this->validate($request, ['note' => Field::textarea()->required()->max(ContactService::REPLY_MAX)]);
        $this->contact->note($visitor, $message, $input->string('note'));
        $this->flash($this->t('contact.note_added'));
        return $this->redirectTo('mod.contact.show', ['id' => $id]);
    }

    #[Post('/{id:int}/state', name: 'state')]
    public function state(Request $request, Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $open = $request->string('state') === 'open';
        $this->contact->setOpen($visitor, $message, $open);
        $this->flash($this->t($open ? 'contact.reopened' : 'contact.closed'));
        return $open ? $this->redirectTo('mod.contact.show', ['id' => $id]) : $this->redirectTo('mod.contact.index');
    }

    #[Post('/{id:int}/assign', name: 'assign')]
    public function assign(Request $request, Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $assignee = $request->string('assignee') === 'me' ? $visitor->id : $request->int('assignee');
        if (!$message->isOpen || $assignee === $message->assignedUserId) {
            return $this->redirectTo('mod.contact.show', ['id' => $id]);
        }
        // Someone else took or handed on the message since the page was shown: say so, change nothing.
        $from = $request->string('from') === '' ? $message->assignedUserId : $request->int('from');
        if ($from !== $message->assignedUserId || !$this->contact->assign($visitor, $message, $assignee)) {
            $this->flash($this->t('moderation.assignment_changed'), 'error');
            return $this->redirectTo('mod.contact.show', ['id' => $id]);
        }
        $this->flash($this->t(match (true) {
            $assignee === 0 => 'contact.unassigned',
            $assignee === $visitor->id => 'contact.taken',
            default => 'contact.assigned',
        }));
        return $this->redirectTo('mod.contact.show', ['id' => $id]);
    }

    #[Post('/{id:int}/delete', name: 'delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $message = $this->message($visitor, $id);
        $this->contact->delete($message);
        // That something is gone, not what or whose it was: it may have been deleted for just that.
        $this->log->record($visitor, 'contact_delete', 'contact', $message->id);
        $this->flash($this->t('contact.deleted'));
        return $this->redirectTo('mod.contact.index');
    }

    private function message(Visitor $visitor, int $id): ContactMessage
    {
        $visitor->authorize(Permission::ModHandleContact);
        return $this->contact->find($id) ?? $this->notFound();
    }
}
