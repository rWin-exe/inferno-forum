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
use Inferno\Layout\Audience;
use Inferno\Layout\Menu;
use Inferno\Layout\MenuEditor;
use Inferno\Layout\MenuItem;
use Inferno\Layout\MenuPlace;
use Inferno\Layout\StandardLink;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/** The links of the main menu and the footer. */
#[RouteGroup(prefix: '/admin/menus', name: 'admin.menus', middleware: [RequireAdmin::class])]
final class MenuAdminController extends Controller
{
    public function __construct(
        private readonly Menu $menu,
        private readonly MenuEditor $editor,
        private readonly AdminLog $log,
        private readonly LocaleNegotiator $locales,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $menus = [];
        foreach (MenuPlace::cases() as $place) {
            $menus[$place->value] = array_map(fn (mixed $entry): array => [
                'key' => MenuEditor::key($entry),
                'item' => $entry instanceof MenuItem ? $entry : null,
                'link' => $entry instanceof MenuItem ? $this->menu->link($entry) : null,
                'page' => $entry instanceof MenuItem ? null : $entry,
            ], $this->editor->entries($place));
        }
        return $this->render('admin/menus/index', [
            'section' => 'menus',
            'menus' => $menus,
            'boardLocale' => $this->locales->defaultLocale(),
        ]);
    }

    #[Get('/create/{place:slug}', name: '.create')]
    public function createForm(Visitor $visitor, string $place): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null, MenuPlace::tryFrom($place) ?? $this->notFound());
    }

    #[Post('/create/{place:slug}')]
    public function create(Request $request, Visitor $visitor, string $place): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $place = MenuPlace::tryFrom($place) ?? $this->notFound();
        $standard = StandardLink::tryFrom($request->string('standard'));
        if ($standard !== null && !in_array($standard, $this->editor->missing($place), true)) {
            throw new ValidationException(['standard' => $this->t('layout.standard_there')]);
        }
        $input = $this->input($request, $standard);
        $id = $this->editor->save(null, $place, $standard, $input['url'], $input['title'], $input['icon'], $input['audience'], $input['active']);
        $this->log->record($visitor, 'menu_create', 'menu', $id, ['place' => $place->value], label: $this->name($id));
        $this->flash($this->t('layout.link_saved'));
        return $this->redirectTo('admin.menus');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $item = $this->editor->find($id) ?? $this->notFound();
        return $this->form($item, $item->place);
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $item = $this->editor->find($id) ?? $this->notFound();
        $input = $this->input($request, $item->standard);
        $before = $this->log->snapshot('menu_items', $id);
        $this->editor->save($id, $item->place, $item->standard, $input['url'], $input['title'], $input['icon'], $input['audience'], $input['active']);
        $this->log->record($visitor, 'menu_update', 'menu', $id, ['place' => $item->place->value], Changes::between($before, $this->log->snapshot('menu_items', $id)), $this->name($id));
        $this->flash($this->t('layout.link_saved'));
        return $this->redirectTo('admin.menus');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $item = $this->editor->find($id) ?? $this->notFound();
        $name = $this->name($id);
        $this->editor->delete($item);
        $this->log->record($visitor, 'menu_delete', 'menu', $id, ['place' => $item->place->value], label: $name);
        $this->flash($this->t('layout.link_deleted'));
        return $this->redirectTo('admin.menus');
    }

    /** One place up or down, for a link or a page. */
    #[Post('/move/{place:slug}', name: '.move')]
    public function move(Request $request, Visitor $visitor, string $place): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $place = MenuPlace::tryFrom($place) ?? $this->notFound();
        if ($this->editor->move($place, $request->string('entry'), $request->string('direction') === 'up')) {
            $this->log->record($visitor, 'menu_order', details: ['place' => $place->value]);
        }
        return $this->redirect($this->url('admin.menus', [], [], 'menu-' . $place->value));
    }

    private function form(?MenuItem $item, MenuPlace $place): Response
    {
        return $this->render('admin/menus/form', [
            'section' => 'menus',
            'item' => $item,
            'place' => $place,
            'standards' => $item === null ? $this->editor->missing($place) : [],
            'icons' => MenuEditor::ICONS,
            'audiences' => Audience::cases(),
        ]);
    }

    /**
     * @return array{url: string, title: string, icon: string, audience: Audience, active: bool}
     */
    private function input(Request $request, ?StandardLink $standard): array
    {
        $input = $this->validate($request, [
            'url' => Field::text()->max(500),
            'title' => $standard === null ? Field::text()->required()->max(60) : Field::text()->max(60),
            'icon' => Field::choice(['', ...MenuEditor::ICONS]),
            'audience' => Field::choice(array_column(Audience::cases(), 'value'))->required(),
            'active' => Field::bool(),
        ]);
        $url = $standard === null ? MenuEditor::address($input->string('url')) : '';
        if ($url === null) {
            throw new ValidationException(['url' => $this->t('layout.url_invalid')]);
        }
        return [
            'url' => $url,
            'title' => $input->string('title'),
            'icon' => $input->string('icon'),
            'audience' => Audience::from($input->string('audience')),
            'active' => $input->bool('active'),
        ];
    }

    private function name(int $id): string
    {
        $item = $this->editor->find($id);
        return $item === null ? '' : $this->menu->link($item)->title;
    }
}
