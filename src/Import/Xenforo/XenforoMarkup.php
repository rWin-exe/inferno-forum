<?php

declare(strict_types=1);

namespace Inferno\Import\Xenforo;

use Closure;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;

/**
 * XenForo's BBCode as the board's Markdown. Its own are quotes that name
 * the post and the member ("Mira, post: 12, member: 3"), mentions
 * ([USER=3]@Mira[/USER]), inline spoilers, and media by the name of a site
 * and the number there.
 */
final readonly class XenforoMarkup
{
    private const array TAGS = ['user', 'ispoiler', 'embed'];

    /** Where the media of some sites are found; of others, the text says what it was. */
    private const array SITES = [
        'youtube' => 'https://www.youtube.com/watch?v=', 'vimeo' => 'https://vimeo.com/', 'dailymotion' => 'https://www.dailymotion.com/video/', 'twitter' => 'https://x.com/i/status/',
        'instagram' => 'https://www.instagram.com/p/', 'imgur' => 'https://imgur.com/', 'reddit' => 'https://www.reddit.com/r/', 'giphy' => 'https://giphy.com/gifs/', 'flickr' => 'https://flic.kr/p/',
        'pinterest' => 'https://www.pinterest.com/pin/', 'soundcloud' => 'https://soundcloud.com/', 'spotify' => 'https://open.spotify.com/', 'twitch' => 'https://www.twitch.tv/',
    ];

    /**
     * @param Closure(int): ?int $post a post there => here
     * @param Closure(int): ?int $file an attachment there => here
     * @param Closure(int): ?string $member a member there => their name here
     * @param array<string, string> $smilies as for MarkdownWriter
     */
    public function __construct(private Closure $post, private Closure $file, private Closure $member, private array $smilies)
    {
    }

    /** @param bool $conversation whether it is a message, whose quotes are of other messages, not posts */
    public function markdown(string $text, bool $conversation = false): string
    {
        return trim($text) === '' ? '' : new MarkdownWriter(
            quotedPost: $conversation ? null : $this->post,
            attachment: fn (array $attributes, string $words): ?int => ctype_digit($words) ? ($this->file)((int) $words) : null,
            textSmilies: array_keys($this->smilies),
            member: fn (string $id, string $name): ?string => ctype_digit($id) ? ($this->member)((int) $id) : null,
            ownSmilies: $this->smilies,
        )->write($this->resolved($this->tree($text)));
    }

    /** The words alone, in their lines. */
    public function plain(string $text): string
    {
        return trim(preg_replace(['/[ \t]+/', '/ ?\n ?/'], [' ', "\n"], $this->tree($text)->text()) ?? '');
    }

    private function tree(string $text): MarkupNode
    {
        // [PLAIN] is what others call [NOPARSE].
        return new BbCodeParser(self::TAGS)->parse(preg_replace('~\[(/?)plain\]~i', '[$1noparse]', $text) ?? $text);
    }

    private function resolved(MarkupNode $node): MarkupNode
    {
        $default = $node->attribute('default');
        $copy = match ($node->tag) {
            'quote' => new MarkupNode('quote', self::quoted($default), $node->source),
            'user' => new MarkupNode('member', ['default' => $default], $node->source),
            'media' => self::media(strtolower($default), trim($node->text()), $node->source),
            // The number of a file that is gone says nothing.
            'attach' => ctype_digit(trim($node->text())) && ($this->file)((int) trim($node->text())) === null ? new MarkupNode() : new MarkupNode('attach', $node->attributes, $node->source),
            default => new MarkupNode($node->tag, $node->attributes, $node->source),
        };
        foreach ($node->tag === 'media' || ($copy->tag === null && $node->tag !== null) ? [] : $node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->resolved($child));
        }
        return $copy;
    }

    /**
     * "Mira, post: 12, member: 3" (XenForo 1: also "Mira, post: 12").
     *
     * @return array<string, string>
     */
    private static function quoted(string $of): array
    {
        $post = preg_match('/,\s*post:\s*(\d+)/i', $of, $m) === 1 ? $m[1] : '';
        return ['author' => trim(preg_replace('/(?:,\s*[a-z_ -]+:\s*\d+)+\s*$/i', '', $of) ?? $of), 'post' => $post];
    }

    /**
     * XenForo keeps the site and what the video or song is called there, in
     * some with what kind it is ("track:4uLU…", "clip:Funny") or where it
     * starts ("dQw4w9WgXcQ:90").
     */
    private static function media(string $site, string $id, string $source): MarkupNode
    {
        $path = match (true) {
            preg_match('~^https?://\S+$~i', $id) === 1 => $id,
            !isset(self::SITES[$site]) => null,
            $site === 'youtube' && preg_match('/^([\w-]{11})(?::(\d+))?/', $id, $m) === 1 => $m[1] . (($m[2] ?? '') !== '' ? "&t={$m[2]}" : ''),
            $site === 'twitch' && preg_match('/^(\d+)$/', $id, $m) === 1 => "videos/{$m[1]}",
            $site === 'twitch' && preg_match('/^clip:([\w-]+)$/', $id, $m) === 1 => "x_/clip/{$m[1]}",
            $site === 'spotify' && preg_match('/^(track|album|playlist|episode|show):(\w+)$/', $id, $m) === 1 => "{$m[1]}/{$m[2]}",
            preg_match('~^[\w./-]+$~', $id) === 1 => $id,
            default => null,
        };
        if ($path === null) {
            $words = new MarkupNode('media', [], $source);
            $words->append(trim("{$site}: {$id}", ': '));
            return $words;
        }
        return new MarkupNode('media', ['url' => $path === $id && str_contains($id, '://') ? $id : self::SITES[$site] . $path], $source);
    }
}
