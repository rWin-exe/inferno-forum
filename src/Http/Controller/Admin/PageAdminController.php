<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Page\Page;
use Inferno\Page\PageAudience;
use Inferno\Page\PagePlacement;
use Inferno\Page\PageService;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/**
 * Pages of the board's own in the Admin control panel: a page's address,
 * audience and place in the footer or the menu, and its title and text in
 * each language, with every earlier text kept to compare and restore.
 */
#[RouteGroup(prefix: '/admin/pages', name: 'admin.pages', middleware: [RequireAdmin::class])]
final class PageAdminController extends Controller
{
    /** Pages may be longer than messages: terms and guides are. */
    private const int MAX_LENGTH = 200_000;

    public function __construct(
        private readonly PageService $pages,
        private readonly LocaleNegotiator $locales,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/pages/index', [
            'section' => 'pages',
            'pages' => $this->pages->all(),
            'boardLocale' => $this->locales->defaultLocale(),
            'languages' => $this->locales->options(),
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null, $this->locales->defaultLocale());
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $input = $this->input($request, null);
        $page = $this->pages->save(null, $input['slug'], $input['audience'], $input['placement'], $input['display_order'], $input['published'], $input['locale'], $input['title'], $input['body'], $visitor->id);
        $this->log->record($visitor, 'page_create', 'page', $page->id, ['slug' => $page->slug, 'locale' => $input['locale']], label: $input['title']);
        $this->flash($this->t('pages.saved'));
        return $this->redirectTo('admin.pages.edit', ['id' => $page->id], ['locale' => $input['locale']]);
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form($this->pages->find($id) ?? $this->notFound(), $this->locale($request->string('locale')));
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $page = $this->pages->find($id) ?? $this->notFound();
        $input = $this->input($request, $page);
        $before = $this->logState($page, $input['locale']);
        $saved = $this->pages->save($page->id, $input['slug'], $input['audience'], $input['placement'], $input['display_order'], $input['published'], $input['locale'], $input['title'], $input['body'], $visitor->id);
        $this->log->record($visitor, 'page_update', 'page', $page->id, ['slug' => $saved->slug, 'locale' => $input['locale']], Changes::between($before, $this->logState($saved, $input['locale'])), $input['title']);
        $this->flash($this->t('pages.saved'));
        return $this->redirectTo('admin.pages.edit', ['id' => $page->id], ['locale' => $input['locale']]);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $page = $this->pages->find($id) ?? $this->notFound();
        $locale = $request->string('locale');
        $title = $page->textFor($locale, $this->locales->defaultLocale())->title ?? $page->slug;
        // One language of a page that has others: only that text goes.
        if ($locale !== '' && isset($page->texts[$locale]) && count($page->texts) > 1) {
            $this->pages->deleteText($page->id, $locale);
            $this->log->record($visitor, 'page_delete_text', 'page', $page->id, ['slug' => $page->slug, 'locale' => $locale], label: $title);
            $this->flash($this->t('pages.text_deleted'));
            return $this->redirectTo('admin.pages.edit', ['id' => $page->id]);
        }
        $this->pages->delete($page->id);
        $this->log->record($visitor, 'page_delete', 'page', $page->id, ['slug' => $page->slug], label: $title);
        $this->flash($this->t('pages.deleted'));
        return $this->redirectTo('admin.pages');
    }

    #[Get('/{id:int}/history', name: '.history')]
    public function history(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $page = $this->pages->find($id) ?? $this->notFound();
        $locale = $this->locale($request->string('locale'));
        $revisions = $this->pages->revisions($page->id, $locale);
        // Each version against the one before it, newest first; a chosen one against the current text.
        $compare = $request->int('compare');
        $chosen = null;
        foreach ($revisions as $revision) {
            if ($revision['id'] === $compare) {
                $chosen = $revision;
            }
        }
        return $this->render('admin/pages/history', [
            'section' => 'pages',
            'page' => $page,
            'locale' => $locale,
            'languages' => $this->locales->options(),
            'revisions' => $revisions,
            'chosen' => $chosen,
            'current' => $page->texts[$locale] ?? null,
        ]);
    }

    #[Post('/{id:int}/restore/{revision:int}', name: '.restore')]
    public function restore(Visitor $visitor, int $id, int $revision): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $page = $this->pages->find($id) ?? $this->notFound();
        $old = $this->pages->revision($revision);
        if ($old === null || $old['page_id'] !== $page->id) {
            $this->notFound();
        }
        $before = $this->logState($page, $old['locale']);
        $saved = $this->pages->save($page->id, $page->slug, $page->audience, $page->placement, $page->displayOrder, $page->isPublished, $old['locale'], $old['title'], $old['body'], $visitor->id);
        $this->log->record($visitor, 'page_restore', 'page', $page->id, ['slug' => $page->slug, 'locale' => $old['locale']], Changes::between($before, $this->logState($saved, $old['locale'])), $old['title']);
        $this->flash($this->t('pages.restored'));
        return $this->redirectTo('admin.pages.edit', ['id' => $page->id], ['locale' => $old['locale']]);
    }

    private function form(?Page $page, string $locale): Response
    {
        return $this->render('admin/pages/form', [
            'section' => 'pages',
            'page' => $page,
            'locale' => $locale,
            'text' => $page?->texts[$locale] ?? null,
            'languages' => $this->locales->options(),
            'audiences' => PageAudience::cases(),
            'placements' => PagePlacement::cases(),
            'maxLength' => self::MAX_LENGTH,
        ]);
    }

    /**
     * @return array{slug: string, audience: PageAudience, placement: PagePlacement, display_order: int, published: bool, locale: string, title: string, body: string}
     */
    private function input(Request $request, ?Page $page): array
    {
        $input = $this->validate($request, [
            'slug' => Field::text()->required()->max(80),
            'audience' => Field::choice(array_map(static fn (PageAudience $a): string => $a->value, PageAudience::cases()))->required(),
            'placement' => Field::choice(array_map(static fn (PagePlacement $p): string => $p->value, PagePlacement::cases()))->required(),
            'display_order' => Field::int()->default(0),
            'published' => Field::bool(),
            'locale' => Field::choice($this->locales->available())->required(),
            'title' => Field::text()->required()->max(150),
            'message' => Field::textarea()->required()->max(self::MAX_LENGTH),
        ]);
        $slug = strtolower($input->string('slug'));
        if (preg_match(PageService::SLUG_PATTERN, $slug) !== 1) {
            throw new ValidationException(['slug' => $this->t('pages.slug_invalid')]);
        }
        if ($this->pages->slugTaken($slug, $page->id ?? 0)) {
            throw new ValidationException(['slug' => $this->t('pages.slug_taken')]);
        }
        return [
            'slug' => $slug,
            'audience' => PageAudience::from($input->string('audience')),
            'placement' => PagePlacement::from($input->string('placement')),
            'display_order' => max(-1000, min(1000, $input->int('display_order'))),
            'published' => $input->bool('published'),
            'locale' => $input->string('locale'),
            'title' => $input->string('title'),
            'body' => $input->string('message'),
        ];
    }

    private function locale(string $requested): string
    {
        return in_array($requested, $this->locales->available(), true) ? $requested : $this->locales->defaultLocale();
    }

    /**
     * @return array<string, mixed>
     */
    private function logState(Page $page, string $locale): array
    {
        $text = $page->texts[$locale] ?? null;
        return [
            'slug' => $page->slug, 'audience' => $page->audience->value, 'placement' => $page->placement->value,
            'display_order' => $page->displayOrder, 'published' => $page->isPublished,
            'title' => $text->title ?? '', 'body' => $text->body ?? '',
        ];
    }
}
