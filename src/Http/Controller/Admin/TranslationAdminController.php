<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translatable;
use Inferno\I18n\TranslationEditor;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * What administrators named themselves (forums, groups, notices …), in the
 * other languages of the board: the original beside its translation.
 */
#[RouteGroup(prefix: '/admin/translations', name: 'admin.translations', middleware: [RequireAdmin::class])]
final class TranslationAdminController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(private readonly TranslationEditor $editor)
    {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $kinds = $this->editor->kinds($visitor);
        [$kind, $locale] = $this->chosen($request, $visitor);
        $filter = $this->filter($request);
        $id = $request->int('id', -1);

        $tabs = [];
        $entries = [];
        foreach ($kinds as $tab) {
            $all = $this->editor->entries($tab, $locale);
            if ($tab === $kind) {
                $entries = $all;
            }
            $tabs[] = ['kind' => $tab, ...TranslationEditor::progress($all)];
        }
        $brought = count($this->editor->brought($entries, $locale));
        // From the page where something is edited: that alone, with what belongs to it.
        $only = $id < 0 ? null : array_find($entries, static fn (array $entry): bool => $entry['item']->type === $kind && $entry['item']->id === $id);
        if ($only !== null) {
            $entries = array_values(array_filter($entries, static fn (array $entry): bool => $entry === $only
                || ($entry['item']->type === Translatable::ThreadFieldOption && $entry['item']->context === $only['item']->name)));
        }
        $shown = TranslationEditor::filter($entries, $filter);
        $pages = max(1, (int) ceil(count($shown) / self::PER_PAGE));
        $page = min($request->page(), $pages);
        return $this->render('admin/translations', [
            'section' => 'translations',
            'tabs' => $tabs,
            'kind' => $kind,
            'locale' => $locale,
            'targets' => $this->editor->languages(),
            'filter' => $filter,
            'filters' => TranslationEditor::FILTERS,
            'counts' => ['missing' => count(TranslationEditor::filter($entries, 'missing')), 'outdated' => count(TranslationEditor::filter($entries, 'outdated'))],
            'only' => $only['item'] ?? null,
            'brought' => $only === null ? $brought : 0,
            'entries' => array_slice($shown, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'page' => $page,
            'pages' => $pages,
            'query' => [
                'kind' => $kind->value,
                'locale' => $locale,
                'filter' => $filter === 'all' ? null : $filter,
                'id' => $only === null ? null : $id,
            ],
        ]);
    }

    #[Post('')]
    public function save(Request $request, Visitor $visitor): Response
    {
        [$kind, $locale] = $this->chosen($request, $visitor);
        $changed = $this->editor->save(
            $visitor,
            $kind,
            $locale,
            static fn (string $input): ?string => is_string($request->input($input)) ? $request->string($input) : null,
            static fn (string $input): bool => $request->bool('fits-' . $input),
        );
        $this->flash($this->t($changed === 0 ? 'translations.nothing_changed' : 'common.saved'));
        $filter = $this->filter($request);
        return $this->redirectTo('admin.translations', [], [
            'kind' => $kind->value,
            'locale' => $locale,
            'filter' => $filter === 'all' ? null : $filter,
            'id' => $request->string('id') === '' ? null : $request->int('id'),
            'page' => $request->page() > 1 ? $request->page() : null,
        ]);
    }

    /** Adds the translations the board brings for names nobody changed since it was installed. */
    #[Post('/brought', name: '.brought')]
    public function addBrought(Request $request, Visitor $visitor): Response
    {
        [$kind, $locale] = $this->chosen($request, $visitor);
        $brought = $this->editor->brought($this->editor->entries($kind, $locale), $locale);
        $this->editor->save($visitor, $kind, $locale, static fn (string $input): ?string => $brought[$input] ?? null, static fn (): bool => false);
        $this->flash($this->t($brought === [] ? 'translations.nothing_changed' : 'common.saved'));
        return $this->redirectTo('admin.translations', [], ['kind' => $kind->value, 'locale' => $locale]);
    }

    /**
     * @return array{Translatable, string}
     */
    private function chosen(Request $request, Visitor $visitor): array
    {
        $kinds = $this->editor->kinds($visitor);
        $requested = $request->string('kind');
        $kind = $requested === '' ? ($kinds[0] ?? throw new ForbiddenException()) : (Translatable::tryFrom($requested) ?? $this->notFound());
        if (!in_array($kind, Translatable::pages(), true)) {
            $this->notFound();
        }
        $visitor->authorize($kind->permission());
        $languages = $this->editor->languages();
        $locale = $request->string('locale');
        return [$kind, array_key_exists($locale, $languages) ? $locale : (string) array_key_first($languages)];
    }

    private function filter(Request $request): string
    {
        return in_array($request->string('filter'), TranslationEditor::FILTERS, true) ? $request->string('filter') : 'all';
    }
}
