<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Emoji\CustomEmoji;
use Inferno\Emoji\EmojiRepository;
use Inferno\Formatter\ExternalImages;
use Inferno\Media\EmbedSites;
use Inferno\Media\VideoPosters;

/**
 * Turns a message's stored HTML into what readers see. The formatter only
 * marks what depends on the board: links to media, which get a player where
 * the board offers that site's, and names that may be one of its own emoji.
 * Those change while messages stay as they are, so nothing has to be written
 * again when an administrator adds an emoji or leaves a site out.
 */
final readonly class MessageHtml
{
    private const string MEDIA = '~<p( data-link-card)?( data-embed="([a-z]+)" data-embed-id="([^"]+)"(?: data-embed-start="\d+")?)>(.*?)</p>~s';
    private const string EMOJI = '~<span data-emoji="([a-z0-9_+\-]+)">([^<]*)</span>~';

    public function __construct(
        private EmojiRepository $emoji,
        private EmbedSites $sites,
        private VideoPosters $posters,
        private MessageRenderer $renderer,
    ) {
    }

    public function show(string $stored): string
    {
        // Text cannot look like a mark: its quotes are escaped.
        if (str_contains($stored, ' data-embed="')) {
            $stored = preg_replace_callback(self::MEDIA, $this->player(...), $stored) ?? $stored;
        }
        if (str_contains($stored, ' data-emoji="')) {
            $stored = preg_replace_callback(self::EMOJI, $this->picture(...), $stored) ?? $stored;
        }
        return $stored;
    }

    /**
     * The place of a player, which loads once the visitor agrees, or the
     * plain link again, which may become a card (LinkCards).
     *
     * @param array<array-key, string> $line
     */
    private function player(array $line): string
    {
        [, $card, $marks, $provider, $id, $link] = $line;
        if (!$this->sites->offers($provider, $id)) {
            return '<p' . $card . '>' . $link . '</p>';
        }
        // Preview frames come through the image proxy, so only where it serves images.
        $poster = $this->renderer->externalImages() === ExternalImages::Proxy ? $this->posters->url($provider, $id) : null;
        return '<figure class="embed"' . $marks . '>'
            . ($poster === null ? '' : '<img src="' . self::escape($poster) . '" alt="" width="640" height="360" loading="lazy" decoding="async">')
            . $link . '</figure>';
    }

    /** @param array<array-key, string> $mark */
    private function picture(array $mark): string
    {
        $emoji = $this->emoji->all()[$mark[1]] ?? null;
        return $emoji === null ? $mark[2] : self::emoji($emoji);
    }

    /** An emoji of the board's own as its picture; people who prefer less motion see an animation's first frame. */
    public static function emoji(CustomEmoji $emoji): string
    {
        $picture = sprintf(
            '<img class="emoji" src="%s" alt="%s" title=":%s:" width="%d" height="%d" loading="lazy" decoding="async" data-emoji="%s">',
            self::escape($emoji->url()),
            self::escape($emoji->label()),
            $emoji->shortcode,
            $emoji->width,
            $emoji->height,
            $emoji->shortcode,
        );
        $still = $emoji->stillUrl();
        return $still === null ? $picture : '<picture><source srcset="' . self::escape($still) . '" media="(prefers-reduced-motion: reduce)">' . $picture . '</picture>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
