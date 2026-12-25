<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\I18n\PseudoLocale;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;

/**
 * The names of a new board's forums and groups in every installed language
 * (the phrases "defaults.…"). The installer writes them; later, whatever
 * still has such a name can be translated by itself.
 */
final class DefaultNames
{
    /** @var array<string, array<string, string>>|null by kind and text field, the phrase of a text in any language */
    private ?array $phrases = null;

    public function __construct(
        private readonly Translator $translator,
    ) {
    }

    /** What the installer calls something in a language. */
    public function text(string $phrase, string $locale): string
    {
        return $this->translator->defaults($locale)['defaults.' . $phrase] ?? '';
    }

    /**
     * A text of a forum or group in another language, if it is one the
     * installer wrote; null as well if the text is in that language already.
     */
    public function translation(Translatable $type, string $field, string $original, string $locale): ?string
    {
        $phrase = $this->phrases()["{$type->value}.{$field}"][$original] ?? null;
        $text = $phrase === null ? '' : $this->text($phrase, $locale);
        return $text === '' || $text === $original ? null : $text;
    }

    /**
     * The titles of a new board's categories and forums in a language.
     *
     * @return list<string>
     */
    public function forumTitles(string $locale): array
    {
        $titles = [];
        foreach (DefaultData::nodes() as $category) {
            $titles[] = $this->text('forum_' . $category['name'], $locale);
            foreach ($category['forums'] as $forum) {
                $titles[] = $this->text('forum_' . $forum['name'], $locale);
            }
        }
        return $titles;
    }

    /**
     * @return list<string> the installed languages, without the made-up ones
     */
    public function locales(): array
    {
        return array_values(array_filter($this->translator->availableLocales(), static fn (string $locale): bool => !PseudoLocale::is($locale)));
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function phrases(): array
    {
        if ($this->phrases === null) {
            $this->phrases = [];
            foreach ($this->locales() as $locale) {
                foreach (DefaultData::groups() as $group) {
                    $this->phrases['group.title'][$this->text('group_' . $group['name'], $locale)] ??= 'group_' . $group['name'];
                    $this->phrases['group.user_title'][$this->text("group_{$group['name']}_title", $locale)] ??= "group_{$group['name']}_title";
                }
                foreach (DefaultData::nodes() as $category) {
                    $this->phrases['forum.title'][$this->text('forum_' . $category['name'], $locale)] ??= 'forum_' . $category['name'];
                    foreach ($category['forums'] as $forum) {
                        $this->phrases['forum.title'][$this->text('forum_' . $forum['name'], $locale)] ??= 'forum_' . $forum['name'];
                        $this->phrases['forum.description'][$this->text("forum_{$forum['name']}_description", $locale)] ??= "forum_{$forum['name']}_description";
                    }
                }
            }
        }
        return $this->phrases;
    }
}
