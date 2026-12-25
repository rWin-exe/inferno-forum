<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use Inferno\Formatter\Formatter;
use Inferno\I18n\Translator;

/** All emoji in the groups the editor offers them in: the board's own by category, then the built-in ones. */
final readonly class EmojiPalette
{
    public function __construct(
        private EmojiRepository $emoji,
        private Translator $translator,
    ) {
    }

    /**
     * An entry is [name, character, words to find it by] for a built-in
     * emoji and [name, address, what it shows, address of the still picture
     * or null] for one of the board's own.
     *
     * @return list<array{title: string, own: bool, emoji: list<array{0: string, 1: string, 2: string, 3?: ?string}>}>
     */
    public function groups(): array
    {
        $groups = [];
        $names = [];
        foreach (Formatter::emojiShortcodes() as $name => $character) {
            $names[$character][] = (string) $name;
        }
        foreach ($this->emoji->byCategory() as ['category' => $category, 'emoji' => $own]) {
            $groups[] = [
                'title' => $category !== '' ? $category : $this->translator->get('emoji.own'),
                'own' => true,
                'emoji' => array_map(static fn (CustomEmoji $e): array => [$e->shortcode, $e->url(), $e->label(), $e->stillUrl()], $own),
            ];
        }
        foreach (Formatter::emojiGroups() as $group => $emoji) {
            $groups[] = [
                'title' => $this->translator->get('emoji.group_' . $group),
                'own' => false,
                'emoji' => array_map(fn (int|string $name, string $character): array => [
                    (string) $name,
                    $character,
                    implode(' ', [...array_diff($names[$character], [(string) $name]), $this->translator->get('emoji_words.' . $name)]),
                ], array_keys($emoji), $emoji),
            ];
        }
        return $groups;
    }
}
