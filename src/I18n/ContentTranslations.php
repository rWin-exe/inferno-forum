<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Inferno\Cache\Cache;
use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Support\Value;
use Time\Duration;

/**
 * What administrators named and wrote (forums, groups, notices …), in the
 * reader's language. A text without a translation shows its original.
 *
 * Whatever loads such things from the database lays the translations over
 * their rows with row(), so everything built on them speaks the reader's
 * language. What is kept for others, in logs and alerts, keeps the original
 * (stored()) and is translated when it is read. The Admin control panel
 * works on the originals, and what leaves the board for other programs has
 * them too (originals()).
 *
 * @phpstan-type Translation array{text: string, html: string|null, version: int, source: string}
 */
final class ContentTranslations
{
    private const string CACHE_KEY = 'content_translations.';

    /** @var array<string, array{texts: array<string, Translation>, titles: array<string, string>}> by locale */
    private array $loaded = [];
    /** @var array<string, string> the originals that row() replaced */
    private array $replaced = [];
    private bool $originals = false;
    private int $changes = 0;

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly Translator $translator,
        private readonly Clock $clock,
        private readonly GuestPageVersion $guestPages,
    ) {
    }

    /**
     * Runs something without any translation, as where the originals are
     * edited or sent to other programs.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function originals(\Closure $work): mixed
    {
        $previous = $this->originals;
        $this->originals = true;
        try {
            return $work();
        } finally {
            $this->originals = $previous;
        }
    }

    /**
     * Which texts are shown at the moment: what was built from rows must be
     * built again when this has changed, as e-mails switch the language.
     */
    public function state(): string
    {
        return ($this->originals ? '' : $this->translator->locale()) . '#' . $this->changes;
    }

    /**
     * A text in the reader's language, or in another one, as for an e-mail.
     *
     * @param string $original what is shown without a translation; an empty text has none
     */
    public function text(Translatable $type, int $id, string $field, string $original, ?string $locale = null): string
    {
        return $original === '' ? '' : ($this->translation($type, $id, $field, $locale)['text'] ?? $original);
    }

    public function setting(Setting $setting, string $original): string
    {
        return $this->text(Translatable::Setting, 0, $setting->value, $original);
    }

    /**
     * A row of the type's table with its texts in the reader's language,
     * rendered ones as well.
     *
     * @param array<string, scalar|null> $row with the column id
     * @return array<string, scalar|null>
     */
    public function row(Translatable $type, array $row): array
    {
        if ($this->originals || $this->of($this->translator->locale())['texts'] === []) {
            return $row;
        }
        $id = (int) $row['id'];
        foreach ($type->fields() as $field) {
            $original = (string) ($row[$field->name] ?? '');
            // Answers are kept by the original of a list: its entries are only labelled (labels()).
            $translation = $original === '' || $field->list ? null : $this->translation($type, $id, $field->name);
            if ($translation === null) {
                continue;
            }
            $this->replaced[self::key($type, $id, $field->name)] = $original;
            $row[$field->name] = $translation['text'];
            if ($field->markdown) {
                $row[$field->name . '_html'] = $translation['html'];
                if (array_key_exists('render_version', $row)) {
                    $row['render_version'] = $translation['version'];
                }
            }
        }
        return $row;
    }

    /**
     * A row that names something of another table: the title of the forum a
     * thread is planned for, say.
     *
     * @param array<string, scalar|null> $row
     * @param string $column the column that has the title
     * @param string $id the column that has the id of what it names
     * @return array<string, scalar|null>
     */
    public function joined(array $row, string $column, Translatable $type, string $id): array
    {
        $title = (string) ($row[$column] ?? '');
        $shown = $this->text($type, (int) ($row[$id] ?? 0), 'title', $title);
        if ($shown !== $title) {
            $this->replaced[self::key($type, (int) ($row[$id] ?? 0), 'title')] = $title;
            $row[$column] = $shown;
        }
        return $row;
    }

    /**
     * The original of a text that came through row(), for what others read as
     * well: logs, alerts, addresses.
     */
    public function stored(Translatable $type, int $id, string $field, string $shown): string
    {
        return $this->replaced[self::key($type, $id, $field)] ?? $shown;
    }

    /** Whether row() replaced this text. */
    public function isTranslated(Translatable $type, int $id, string $field): bool
    {
        return isset($this->replaced[self::key($type, $id, $field)]);
    }

    /**
     * The entries of a list in the reader's language.
     *
     * @return array<string, string> entry => what readers see, for those with a translation
     */
    public function labels(Translatable $type, int $id, string $field): array
    {
        $translation = $this->translation($type, $id, $field);
        if ($translation === null) {
            return [];
        }
        // By what the list said when it was translated: it may have changed since.
        $entries = self::lines($translation['source']);
        $labels = self::lines($translation['text']);
        return count($entries) === count($labels) ? array_combine($entries, $labels) : [];
    }

    /** The title a group or the message count gives a member, by its original. */
    public function memberTitle(string $original): string
    {
        return $original === '' || $this->originals ? $original : ($this->of($this->translator->locale())['titles'][$original] ?? $original);
    }

    /**
     * Every translation of a type into a language, as saved.
     *
     * @return array<string, Translation> by "id:field"
     */
    public function all(Translatable $type, string $locale): array
    {
        $all = [];
        foreach ($this->db->select('SELECT content_id, field, text, html, render_version, source FROM content_translations WHERE content_type = ? AND locale = ?', [$type->value, $locale]) as $row) {
            $all[$row['content_id'] . ':' . $row['field']] = self::translationOf($row);
        }
        return $all;
    }

    /** Saves a translation; an empty text removes it. Readers see it after refresh(), once everything is saved. */
    public function save(Translatable $type, int $id, string $field, string $locale, string $text, string $source, ?string $html = null, int $version = 0): void
    {
        $key = ['content_type' => $type->value, 'content_id' => $id, 'field' => $field, 'locale' => $locale];
        if ($text === '') {
            $this->db->delete('content_translations', $key);
        } else {
            $this->db->upsert('content_translations', [
                ...$key, 'text' => $text, 'html' => $html, 'render_version' => $version,
                'source' => $source, 'updated_at' => $this->clock->timestamp(),
            ], array_keys($key));
        }
    }

    /** Keeps a translation's Markdown as rendered anew, after the formatter changed. */
    public function rendered(Translatable $type, int $id, string $field, string $html, int $version): void
    {
        $this->db->update('content_translations', ['html' => $html, 'render_version' => $version], [
            'content_type' => $type->value, 'content_id' => $id, 'field' => $field, 'locale' => $this->translator->locale(),
        ]);
    }

    /**
     * Removes the translations of what was deleted.
     *
     * @param list<int> $ids
     */
    public function forget(Translatable $type, array $ids): void
    {
        if ($ids !== [] && $this->db->execute('DELETE FROM content_translations WHERE content_type = ? AND content_id IN (?)', [$type->value, $ids]) > 0) {
            $this->refresh();
        }
    }

    /** Has every page read the translations again, also those kept for guests. */
    public function refresh(): void
    {
        foreach ($this->translator->availableLocales() as $locale) {
            $this->cache->delete(self::CACHE_KEY . $locale);
        }
        $this->loaded = [];
        $this->replaced = [];
        $this->changes++;
        $this->guestPages->invalidate();
    }

    /**
     * The entries of a list, one per line, without blank lines.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map(mb_trim(...), explode("\n", $text)), static fn (string $line): bool => $line !== ''));
    }

    /**
     * @return Translation|null
     */
    private function translation(Translatable $type, int $id, string $field, ?string $locale = null): ?array
    {
        if ($locale === null && $this->originals) {
            return null;
        }
        return $this->of($locale ?? $this->translator->locale())['texts'][self::key($type, $id, $field)] ?? null;
    }

    /**
     * @return array{texts: array<string, Translation>, titles: array<string, string>}
     */
    private function of(string $locale): array
    {
        // Bounded lifetime: with one cache per web server, a change made on one
        // reaches the others within a minute.
        return $this->loaded[$locale] ??= $this->cache->remember(self::CACHE_KEY . $locale, Duration::fromSeconds(60), function () use ($locale): array {
            $texts = [];
            foreach ($this->db->select('SELECT content_type, content_id, field, text, html, render_version, source FROM content_translations WHERE locale = ?', [$locale]) as $row) {
                $texts[$row['content_type'] . ':' . $row['content_id'] . ':' . $row['field']] = self::translationOf($row);
            }
            // Titles come with the members who have them, not with their group or step.
            $titles = [];
            foreach ($texts === [] ? [] : [
                "SELECT g.user_title AS original, t.text FROM content_translations t INNER JOIN user_groups g ON g.id = t.content_id
                 WHERE t.content_type = 'group' AND t.field = 'user_title' AND t.locale = ? ORDER BY g.id",
                "SELECT l.title AS original, t.text FROM content_translations t INNER JOIN title_ladder l ON l.min_messages = t.content_id
                 WHERE t.content_type = 'title_ladder' AND t.field = 'title' AND t.locale = ? ORDER BY l.min_messages",
            ] as $sql) {
                foreach ($this->db->select($sql, [$locale]) as $row) {
                    $titles[(string) $row['original']] ??= (string) $row['text'];
                }
            }
            return ['texts' => $texts, 'titles' => $titles];
        });
    }

    /**
     * @param array<string, scalar|null> $row
     * @return Translation
     */
    private static function translationOf(array $row): array
    {
        return [
            'text' => (string) $row['text'],
            'html' => $row['html'] === null ? null : Value::string($row['html']),
            'version' => (int) $row['render_version'],
            'source' => (string) $row['source'],
        ];
    }

    private static function key(Translatable $type, int $id, string $field): string
    {
        return $type->value . ':' . $id . ':' . $field;
    }
}
