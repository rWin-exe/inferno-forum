<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Conversation\ConversationFolder;
use Inferno\Conversation\ConversationFolders;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/** The folders members sort their conversations into. */
#[RouteGroup(prefix: '/conversations/folders', middleware: [RequireMember::class])]
final class ConversationFolderController extends Controller
{
    /** The choice "a new folder" when conversations are moved. */
    private const string CREATE = 'new';

    public function __construct(private readonly ConversationFolders $folders)
    {
    }

    #[Get('', name: 'conversation.folders')]
    public function index(Visitor $visitor): Response
    {
        return $this->render('conversations/folders', [
            'folders' => $this->folders->all($visitor->id),
            'max' => ConversationFolders::MAX,
            'titleLength' => ConversationFolders::TITLE_LENGTH,
        ]);
    }

    #[Post('')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->folders->create($visitor->id, $this->validate($request, ['title' => Field::text()])->string('title'));
        $this->flash($this->t('conversations.folder_created'));
        return $this->redirectTo('conversation.folders');
    }

    #[Post('/{id:int}', name: 'conversation.folder.rename')]
    public function rename(Request $request, Visitor $visitor, int $id): Response
    {
        $this->folders->rename($visitor->id, $this->folder($visitor, $id), $this->validate($request, ['title' => Field::text()])->string('title'));
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('conversation.folders');
    }

    #[Post('/{id:int}/delete', name: 'conversation.folder.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $this->folders->delete($visitor->id, $this->folder($visitor, $id));
        $this->flash($this->t('conversations.folder_deleted'));
        return $this->redirectTo('conversation.folders');
    }

    /** Sorts one or more conversations into a folder, a new one, or back into the inbox. */
    #[Post('/move', name: 'conversation.move')]
    public function move(Request $request, Visitor $visitor): Response
    {
        $input = $this->validate($request, [
            'ids' => Field::intList()->required(),
            'folder' => Field::text()->required()->pattern('/^(\d{1,18}|' . self::CREATE . ')$/', 'validation.invalid'),
            'title' => Field::text(),
        ]);
        if ($input->string('folder') === self::CREATE) {
            $id = $this->folders->create($visitor->id, $input->string('title'));
        } else {
            $id = (int) $input->string('folder');
            if ($id !== ConversationFolders::INBOX) {
                $this->folder($visitor, $id);
            }
        }
        $this->folders->move($visitor->id, array_slice($input->ints('ids'), 0, 100), $id);
        $this->flash($id === ConversationFolders::INBOX
            ? $this->t('conversations.moved_to_inbox')
            : $this->t('conversations.moved', ['folder' => $this->folder($visitor, $id)->title]));
        return $this->safeRedirect($request->string('return'), $this->url('conversations'));
    }

    private function folder(Visitor $visitor, int $id): ConversationFolder
    {
        return $this->folders->find($visitor->id, $id) ?? $this->notFound();
    }
}
