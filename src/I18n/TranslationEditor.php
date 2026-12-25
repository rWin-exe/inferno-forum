<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Exception\ValidationException;
use Inferno\Install\DefaultNames;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;

/**
 * Writing what administrators named in other languages: what there is to
 * translate, what a language still misses, where an original changed since,
 * and saving.
 *
 * @phpstan-import-type Translation from ContentTranslations
 * @phpstan-type Entry array{item: TranslatableItem, translations: array<string, Translation>, outdated: list<string>}
 */
final readonly class TranslationEditor
{
    /** The lists: everything, what has a text without a translation, and what changed since. */
    public const array FILTERS = ['all', 'missing', 'outdated'];

    public function __construct(
        private Connection $db,
        private ContentTranslations $translations,
        private NodeRepository $nodes,
        private Settings $settings,
        private MessageRenderer $renderer,
        private Translator $translator,
        private LocaleNegotiator $locales,
        private AdminLog $log,
        private DefaultNames $defaultNames,
        private LanguageSections $sections,
    ) {
    }

    /**
     * The languages to translate into, by code: the board's own is where the
     * originals usually are, so it comes last.
     *
     * @return array<string, string>
     */
    public function languages(): array
    {
        $languages = array_filter($this->locales->options(), static fn (string $locale): bool => !PseudoLocale::is($locale), ARRAY_FILTER_USE_KEY);
        $own = $this->locales->defaultLocale();
        return array_diff_key($languages, [$own => true]) + $languages;
    }

    /**
     * The kinds of things the visitor may translate, each a page of its own.
     *
     * @return list<Translatable>
     */
    public function kinds(Visitor $visitor): array
    {
        return array_values(array_filter(Translatable::pages(), static fn (Translatable $kind): bool => $visitor->can($kind->permission())));
    }

    /**
     * What a page has to translate, with what a language says so far. A forum
     * whose members write in that language has its names in it already.
     *
     * @return list<Entry>
     */
    public function entries(Translatable $kind, string $locale): array
    {
        $entries = [];
        $saved = [];
        foreach ($this->items($kind) as $item) {
            $saved[$item->type->value] ??= $this->translations->all($item->type, $locale);
            $translations = [];
            $outdated = [];
            foreach ($item->texts as $field => $original) {
                $translation = $saved[$item->type->value][$item->id . ':' . $field] ?? null;
                if ($translation !== null) {
                    $translations[$field] = $translation;
                    if ($translation['source'] !== $original) {
                        $outdated[] = $field;
                    }
                }
            }
            if ($translations === [] && $item->type === Translatable::Forum && $this->sections->of($item->id) === $locale) {
                continue;
            }
            $entries[] = ['item' => $item, 'translations' => $translations, 'outdated' => $outdated];
        }
        return $entries;
    }

    /**
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    public static function filter(array $entries, string $filter): array
    {
        return array_values(array_filter($entries, static fn (array $entry): bool => match ($filter) {
            'missing' => count($entry['translations']) < count($entry['item']->texts),
            'outdated' => $entry['outdated'] !== [],
            default => true,
        }));
    }

    /**
     * How many texts there are, and how many have a translation.
     *
     * @param list<Entry> $entries
     * @return array{total: int, translated: int}
     */
    public static function progress(array $entries): array
    {
        return [
            'total' => array_sum(array_map(static fn (array $entry): int => count($entry['item']->texts), $entries)),
            'translated' => array_sum(array_map(static fn (array $entry): int => count($entry['translations']), $entries)),
        ];
    }

    /**
     * Translations the board brings for texts that still are as the
     * installer wrote them, where nothing else is written yet.
     *
     * @param list<Entry> $entries
     * @return array<string, string> by input
     */
    public function brought(array $entries, string $locale): array
    {
        $brought = [];
        foreach ($entries as ['item' => $item, 'translations' => $translations]) {
            foreach ($item->fields() as $field) {
                $text = isset($translations[$field->name]) ? null : $this->defaultNames->translation($item->type, $field->name, $item->texts[$field->name], $locale);
                if ($text !== null) {
                    $brought[$item->input($field)] = $text;
                }
            }
        }
        return $brought;
    }

    /**
     * Saves the texts of a form. A text left empty shows the original again.
     *
     * @param \Closure(string): ?string $text what was entered into an input; null when the form did not have it
     * @param \Closure(string): bool $fits whether a translation still fits its changed original
     * @return int how many things changed
     */
    public function save(Visitor $visitor, Translatable $kind, string $locale, \Closure $text, \Closure $fits): int
    {
        $errors = [];
        $changed = [];
        foreach ($this->entries($kind, $locale) as $entry) {
            $item = $entry['item'];
            foreach ($item->fields() as $field) {
                $entered = $text($item->input($field));
                if ($entered === null) {
                    continue;
                }
                $new = $field->multiline ? mb_trim(Str::clean($entered)) : Str::squish(Str::clean($entered, multiline: false));
                $before = $entry['translations'][$field->name] ?? null;
                $confirmed = in_array($field->name, $entry['outdated'], true) && $fits($item->input($field));
                if ($new === ($before['text'] ?? '') && !$confirmed) {
                    continue;
                }
                $error = $new === '' ? null : $this->refusal($field, $item->texts[$field->name], $new);
                if ($error !== null) {
                    $errors[$item->input($field)] = $error;
                    continue;
                }
                $changed[] = [$item, $field, $before['text'] ?? '', $new];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($changed === []) {
            return 0;
        }
        $logged = [];
        $this->db->transaction(function () use ($changed, $locale, $visitor, &$logged): void {
            foreach ($changed as [$item, $field, $before, $new]) {
                $html = $field->markdown && $new !== '' ? $this->render($item->type, $new) : null;
                $this->translations->save($item->type, $item->id, $field->name, $locale, $new, $item->texts[$field->name], $html, $html === null ? 0 : $this->renderer->version());
                $key = $item->type->value . ':' . $item->id;
                $logged[$key] ??= ['item' => $item, 'before' => [], 'after' => []];
                $logged[$key]['before'][$field->name] = $before;
                $logged[$key]['after'][$field->name] = $new;
            }
            foreach ($logged as ['item' => $item, 'before' => $before, 'after' => $after]) {
                $changes = Changes::between($before, $after);
                if ($changes !== []) {
                    $this->log->record($visitor, 'translation_update', $item->type->logTarget(), $item->id, ['locale' => $locale], $changes, $item->name);
                }
            }
        });
        // Not before the texts are there for whoever reads them next.
        $this->translations->refresh();
        return count($logged);
    }

    /** Why a translation cannot be saved. */
    private function refusal(TranslatableField $field, string $original, string $text): ?string
    {
        $entries = $field->list ? count(ContentTranslations::lines($original)) : 0;
        return match (true) {
            mb_strlen($text) > $field->maxLength => $this->translator->get('translations.too_long', ['max' => $field->maxLength]),
            $field->list && count(ContentTranslations::lines($text)) !== $entries => $this->translator->get('translations.lines', ['count' => $entries]),
            default => null,
        };
    }

    /** As the original is rendered where it is saved. */
    private function render(Translatable $type, string $text): string
    {
        return $type === Translatable::Notice
            ? $this->renderer->render($text, inline: true, allowImages: false)->html
            : $this->renderer->render($text)->html;
    }

    /**
     * @return list<TranslatableItem> in the order of the page they are edited on
     */
    private function items(Translatable $kind): array
    {
        return match ($kind) {
            Translatable::Forum => $this->forums(),
            Translatable::ThreadField, Translatable::ThreadFieldOption => $this->threadFields(),
            Translatable::Group, Translatable::Title => [
                ...$this->from(Translatable::Group, 'SELECT id, title, user_title, description FROM user_groups ORDER BY display_priority DESC, id'),
                ...$this->from(Translatable::Title, 'SELECT min_messages AS id, title FROM title_ladder ORDER BY min_messages'),
            ],
            Translatable::Prefix => $this->from($kind, 'SELECT id, title FROM thread_prefixes ORDER BY display_order, title, id'),
            Translatable::Trophy => $this->from($kind, 'SELECT id, title, description FROM trophies ORDER BY display_order, id'),
            Translatable::ProfileField => $this->from($kind, 'SELECT id, title, description, choices FROM profile_fields ORDER BY display_order, id'),
            // Those the board brings have a phrase of the interface instead of a name.
            Translatable::Reaction => $this->from($kind, "SELECT id, title FROM reactions WHERE phrase = '' ORDER BY display_order, id"),
            Translatable::Notice => $this->from($kind, 'SELECT id, title, message FROM notices ORDER BY display_order, id'),
            Translatable::Menu => $this->from($kind, 'SELECT id, title FROM menu_items ORDER BY place DESC, display_order, id'),
            Translatable::Block => $this->from($kind, 'SELECT id, title, body FROM blocks ORDER BY place DESC, display_order, id'),
            Translatable::Setting => $this->settings(),
        };
    }

    /**
     * @return list<TranslatableItem>
     */
    private function from(Translatable $type, string $sql): array
    {
        $items = [];
        foreach ($this->db->select($sql) as $row) {
            $item = $this->item($type, $row);
            if ($item->texts !== []) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function item(Translatable $type, array $row, string $context = ''): TranslatableItem
    {
        $texts = [];
        foreach ($type->fields() as $field) {
            $text = (string) ($row[$field->name] ?? '');
            if (mb_trim($text) !== '') {
                $texts[$field->name] = $text;
            }
        }
        $name = (string) ($row['title'] ?? '');
        return new TranslatableItem($type, (int) $row['id'], $name !== '' ? $name : Str::limit(Str::squish((string) ($row['message'] ?? '')), 60), $context, $texts);
    }

    /**
     * @return list<TranslatableItem>
     */
    private function forums(): array
    {
        $rows = $this->db->table('nodes')->select('id', 'title', 'description', 'rules', 'thread_template')->get();
        $rows = array_column($rows, null, 'id');
        $items = [];
        foreach ($this->nodes->tree()->flatten() as ['node' => $node]) {
            if (isset($rows[$node->id])) {
                $items[] = $this->item(Translatable::Forum, $rows[$node->id]);
            }
        }
        return $items;
    }

    /**
     * Each field with its options.
     *
     * @return list<TranslatableItem>
     */
    private function threadFields(): array
    {
        $options = [];
        foreach ($this->db->select('SELECT id, field_id, title FROM thread_field_options ORDER BY display_order, id') as $row) {
            $options[(int) $row['field_id']][] = $row;
        }
        $items = [];
        foreach ($this->db->select('SELECT id, title, description, unit FROM thread_fields ORDER BY display_order, id') as $row) {
            $items[] = $this->item(Translatable::ThreadField, $row);
            foreach ($options[(int) $row['id']] ?? [] as $option) {
                $items[] = $this->item(Translatable::ThreadFieldOption, $option, (string) $row['title']);
            }
        }
        return $items;
    }

    /**
     * @return list<TranslatableItem>
     */
    private function settings(): array
    {
        $row = ['id' => 0];
        foreach (Translatable::Setting->fields() as $field) {
            $row[$field->name] = $this->settings->string(Setting::from($field->name));
        }
        $item = $this->item(Translatable::Setting, $row);
        return $item->texts === [] ? [] : [$item];
    }
}
