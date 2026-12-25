<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\PhraseOverrides;
use Inferno\I18n\PhrasePlaceholders;
use Inferno\I18n\Translator;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/**
 * Changing any text of the interface and the e-mails, per language: search,
 * see what is changed and where the original changed since, edit and reset.
 */
#[RouteGroup(prefix: '/admin/phrases', name: 'admin.phrases', middleware: [RequireAdmin::class])]
final class PhraseAdminController extends Controller
{
    private const int PER_PAGE = 50;

    /** The lists: every text, those the board changed, and changed ones whose original changed since. */
    public const array FILTERS = ['all', 'changed', 'outdated'];

    public function __construct(
        private readonly PhraseOverrides $overrides,
        private readonly Translator $translator,
        private readonly LocaleNegotiator $locales,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $locale = $this->locale($request->string('locale'));
        $filter = in_array($request->string('filter'), self::FILTERS, true) ? $request->string('filter') : 'all';
        $query = trim($request->string('q'));
        $defaults = $this->translator->defaults($locale);
        $overrides = $this->overrides->all($locale);

        $rows = [];
        foreach ($defaults as $key => $original) {
            $override = $overrides[$key] ?? null;
            $outdated = $override !== null && PhraseOverrides::outdated($original, $override['original_hash']);
            if (($filter === 'changed' && $override === null) || ($filter === 'outdated' && !$outdated)) {
                continue;
            }
            $text = $override['text'] ?? $original;
            if ($query !== '' && !str_contains(mb_strtolower($key), mb_strtolower($query))
                && !str_contains(mb_strtolower($text), mb_strtolower($query)) && !str_contains(mb_strtolower($original), mb_strtolower($query))) {
                continue;
            }
            $rows[] = ['key' => $key, 'text' => $text, 'changed' => $override !== null, 'outdated' => $outdated];
        }
        $page = $request->page();
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        return $this->render('admin/phrases/index', [
            'section' => 'phrases',
            'rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'total' => count($rows),
            'counts' => ['changed' => count(array_intersect_key($overrides, $defaults)), 'outdated' => count(array_filter(
                array_intersect_key($overrides, $defaults),
                static fn (array $override, string $key): bool => PhraseOverrides::outdated($defaults[$key], $override['original_hash']),
                ARRAY_FILTER_USE_BOTH,
            ))],
            'locale' => $locale,
            'languages' => $this->locales->options(),
            'filter' => $filter,
            'filters' => self::FILTERS,
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    #[Get('/edit', name: '.edit')]
    public function edit(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $locale = $this->locale($request->string('locale'));
        $key = $request->string('key');
        $original = $this->translator->defaults($locale)[$key] ?? $this->notFound();
        $override = $this->overrides->all($locale)[$key] ?? null;
        return $this->render('admin/phrases/edit', [
            'section' => 'phrases',
            'locale' => $locale,
            'languages' => $this->locales->options(),
            'key' => $key,
            'original' => $original,
            // The English text beside another language's, as translators know it.
            'english' => $locale !== 'en' ? ($this->translator->defaults('en')[$key] ?? null) : null,
            'text' => $override['text'] ?? $original,
            'changed' => $override !== null,
            'outdated' => $override !== null && PhraseOverrides::outdated($original, $override['original_hash']),
            'placeholders' => PhrasePlaceholders::names($original),
            'maxLength' => PhraseOverrides::MAX_LENGTH,
        ]);
    }

    #[Post('/edit')]
    public function save(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $locale = $this->locale($request->string('locale'));
        $key = $request->string('key');
        $original = $this->translator->defaults($locale)[$key] ?? $this->notFound();
        $input = $this->validate($request, ['text' => Field::textarea()->max(PhraseOverrides::MAX_LENGTH)]);
        $before = $this->overrides->all($locale)[$key]['text'] ?? $original;
        $this->overrides->save($visitor, $locale, $key, $original, $input->string('text'));
        $after = $this->overrides->all($locale)[$key]['text'] ?? $original;
        if ($after !== $before) {
            $this->log->record($visitor, 'phrase_update', 'phrase', 0, ['key' => $key, 'locale' => $locale], Changes::between(['text' => $before], ['text' => $after]), $key);
        }
        $this->flash($this->t('phrases.saved'));
        return $this->redirectTo('admin.phrases.edit', [], ['locale' => $locale, 'key' => $key]);
    }

    #[Post('/reset', name: '.reset')]
    public function reset(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $locale = $this->locale($request->string('locale'));
        $key = $request->string('key');
        $original = $this->translator->defaults($locale)[$key] ?? $this->notFound();
        $before = $this->overrides->all($locale)[$key]['text'] ?? null;
        if ($before !== null) {
            $this->overrides->reset($locale, $key);
            $this->log->record($visitor, 'phrase_reset', 'phrase', 0, ['key' => $key, 'locale' => $locale], Changes::between(['text' => $before], ['text' => $original]), $key);
        }
        $this->flash($this->t('phrases.reset_done'));
        return $this->redirectTo('admin.phrases.edit', [], ['locale' => $locale, 'key' => $key]);
    }

    /** A language the board offers; the board's own otherwise. */
    private function locale(string $requested): string
    {
        return array_key_exists($requested, $this->locales->options()) ? $requested : $this->locales->defaultLocale();
    }
}
