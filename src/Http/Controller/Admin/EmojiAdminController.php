<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Emoji\CustomEmoji;
use Inferno\Emoji\EmojiException;
use Inferno\Emoji\EmojiImage;
use Inferno\Emoji\EmojiLibrary;
use Inferno\Emoji\EmojiRepository;
use Inferno\Formatter\Formatter;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Http\UploadedFile;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Storage\StorageException;
use Inferno\Support\Str;
use Inferno\Validation\Field;

/** The board's own emoji, managed by administrators who may change settings. */
#[RouteGroup(prefix: '/admin/emoji', name: 'admin.emoji', middleware: [RequireAdmin::class])]
final class EmojiAdminController extends Controller
{
    /** Files that were left out are named, this many of them. */
    private const int NAMED_PROBLEMS = 20;

    public function __construct(
        private readonly EmojiRepository $emoji,
        private readonly EmojiLibrary $library,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/emoji/index', [
            'section' => 'emoji',
            'groups' => $this->emoji->byCategory(),
            'categories' => $this->emoji->categories(),
            'count' => count($this->emoji->all()),
            'builtIn' => count(Formatter::emojiShortcodes()),
            'problems' => $this->session()->flashed('emoji_problems', []),
            'limits' => [
                'count' => max(1, (int) ini_get('max_file_uploads')),
                'size' => intdiv(EmojiImage::MAX_BYTES, 1024),
                'side' => EmojiImage::MAX_SIDE,
                'animated' => intdiv(EmojiImage::MAX_ANIMATED_BYTES, 1024),
            ],
            'maxCategory' => EmojiLibrary::MAX_CATEGORY,
        ]);
    }

    /** Adds one emoji for every picture; those that cannot be used are named, the others added. */
    #[Post('')]
    public function add(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $input = $this->validate($request, ['category' => Field::text()->max(EmojiLibrary::MAX_CATEGORY)]);
        $files = array_filter($request->files('pictures'), static fn (UploadedFile $file): bool => $file->error !== UPLOAD_ERR_NO_FILE);
        $added = [];
        $problems = [];
        foreach ($files as $file) {
            $name = Str::clean($file->clientName, multiline: false);
            try {
                if (!$file->isValid()) {
                    throw new EmojiException(in_array($file->error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'emoji.too_large' : 'emoji.not_an_image', ['size' => intdiv(EmojiImage::MAX_BYTES, 1024)]);
                }
                $code = EmojiLibrary::codeFrom(pathinfo($name, PATHINFO_FILENAME));
                if ($code === '') {
                    throw new EmojiException('emoji.no_name');
                }
                $added[] = ':' . $this->library->add($file->path, $code, $input->string('category'), order: 0, anyCode: true)->shortcode . ':';
            } catch (EmojiException $e) {
                $problems[] = ['file' => Str::limit($name, 80), 'problem' => $this->library->explain($e)];
            } catch (StorageException) {
                $problems[] = ['file' => Str::limit($name, 80), 'problem' => $this->t('emoji.storage_failed')];
                break;
            }
        }
        if ($added !== []) {
            $this->log->record($visitor, 'emoji_add', 'emoji', details: ['count' => count($added)], label: implode(' ', $added));
            $this->flash($this->t('emoji.added', ['count' => count($added)]));
        } elseif ($problems === []) {
            $this->flash($this->t('emoji.choose_files'), 'error');
        }
        if ($problems !== []) {
            $this->session()->flash('emoji_problems', array_slice($problems, 0, self::NAMED_PROBLEMS));
        }
        return $this->redirectTo('admin.emoji');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/emoji/edit', [
            'section' => 'emoji',
            'emoji' => $this->find($id),
            'categories' => $this->emoji->categories(),
            'maxShortcode' => EmojiLibrary::MAX_SHORTCODE,
            'maxName' => EmojiLibrary::MAX_NAME,
            'maxCategory' => EmojiLibrary::MAX_CATEGORY,
        ]);
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $emoji = $this->find($id);
        $input = $this->validate($request, [
            'shortcode' => Field::text()->required()->max(EmojiLibrary::MAX_SHORTCODE + 2),
            'name' => Field::text()->max(EmojiLibrary::MAX_NAME),
            'category' => Field::text()->max(EmojiLibrary::MAX_CATEGORY),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(0),
        ]);
        $picture = $request->file('picture');
        // The colons around it are often typed along.
        $new = $this->library->update($emoji, trim($input->string('shortcode'), ':'), $input->string('name'), $input->string('category'), $input->int('display_order'), $picture !== null && $picture->isValid() ? $picture->path : null);
        $changes = Changes::between(self::logged($emoji), self::logged($new));
        if ($changes !== []) {
            $this->log->record($visitor, 'emoji_update', 'emoji', $emoji->id, changes: $changes, label: ':' . $new->shortcode . ':');
        }
        $this->flash($this->t('emoji.saved'));
        return $this->redirectTo('admin.emoji');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $emoji = $this->find($id);
        $this->library->delete($emoji);
        $this->log->record($visitor, 'emoji_delete', 'emoji', $emoji->id, label: ':' . $emoji->shortcode . ':');
        $this->flash($this->t('emoji.deleted'));
        return $this->redirectTo('admin.emoji');
    }

    private function find(int $id): CustomEmoji
    {
        return $this->emoji->find($id) ?? $this->notFound();
    }

    /** @return array<string, string|int> */
    private static function logged(CustomEmoji $emoji): array
    {
        return ['shortcode' => $emoji->shortcode, 'description' => $emoji->name, 'category' => $emoji->category, 'display_order' => $emoji->displayOrder, 'picture' => $emoji->file];
    }
}
