<?php

declare(strict_types=1);

namespace Inferno\Formatter;

use Inferno\Formatter\Internal\BlockParser;
use Inferno\Formatter\Internal\Emoji;
use Inferno\Formatter\Internal\HtmlRenderer;
use Inferno\Formatter\Internal\InlineParser;
use Inferno\Formatter\Internal\Sanitizer;
use Inferno\Formatter\Internal\SyntaxHighlighter;
use Inferno\Formatter\Internal\TextRenderer;
use Inferno\Formatter\Internal\UrlPolicy;

/**
 * Markdown+ formatter: CommonMark-style Markdown plus forum blocks
 * ([quote], [spoiler]), mentions, emoji shortcodes and attachment embeds.
 *
 * Secure by construction: the source is parsed into an AST and rendered by
 * code that escapes every text node and validates every URL. Raw HTML in
 * the source is never interpreted. Parsing is linear in the input size and
 * all nesting is capped, so hostile input cannot exhaust CPU or memory.
 */
final class Formatter
{
    /** Bump when the produced HTML changes; cached renderings are refreshed. */
    public const int VERSION = 1;

    /** Distinct mentions resolved per message (anti mass-mention). */
    public const int MAX_MENTIONS = 50;

    public function __construct(private ?MentionResolver $mentions = null)
    {
    }

    /**
     * The languages fenced code is highlighted in, by grammar name ("php",
     * "javascript", …); each has several fence names.
     *
     * @return list<string>
     */
    public static function highlightedLanguages(): array
    {
        return SyntaxHighlighter::grammars();
    }

    /**
     * The emoji shortcodes, without their colons, and what they become.
     * Short names made only of digits, such as "100", are integer keys.
     *
     * @return array<int|string, string>
     */
    public static function emojiShortcodes(): array
    {
        return Emoji::MAP;
    }

    /**
     * The built-in emoji in groups, each under one name, for choosing among them.
     *
     * @return array{faces: array<int|string, string>, hands: array<int|string, string>, symbols: array<int|string, string>, things: array<int|string, string>}
     */
    public static function emojiGroups(): array
    {
        return ['faces' => Emoji::FACES, 'hands' => Emoji::HANDS, 'symbols' => Emoji::SYMBOLS, 'things' => Emoji::THINGS];
    }

    public function format(string $source, FormatOptions $options = new FormatOptions()): FormattedMessage
    {
        $source = Sanitizer::clean($source);

        $inline = new InlineParser();
        $document = new BlockParser($inline)->parse($source, $options->inline);

        $resolved = [];
        $groups = [];
        if ($inline->mentionNames !== [] && $this->mentions !== null) {
            $names = array_slice(array_map(strval(...), array_values($inline->mentionNames)), 0, self::MAX_MENTIONS);
            foreach ($this->mentions->resolve($names) as $name => $user) {
                $resolved[mb_strtolower((string) $name)] = $user;
            }
            // Names that are no member's may be a group's, where groups can be mentioned.
            $unresolved = array_values(array_filter($names, static fn (string $name): bool => !isset($resolved[mb_strtolower($name)])));
            if ($options->groupMentions && $unresolved !== [] && $this->mentions instanceof GroupMentionResolver) {
                foreach ($this->mentions->resolveGroups($unresolved) as $name => $group) {
                    $groups[mb_strtolower((string) $name)] = $group;
                }
            }
        }

        $renderer = new HtmlRenderer($options, new UrlPolicy($options->siteHost, $options->directory), $resolved, $groups);
        $html = $renderer->render($document);

        return new FormattedMessage(
            html: $html,
            text: new TextRenderer($resolved)->render($document),
            mentionedUserIds: $renderer->mentionedUserIds(),
            quotedPostIds: $renderer->quotedPostIds(),
            attachmentIds: $renderer->attachmentIds(),
            linkCount: $renderer->linkCount(),
            mentionedGroupIds: $renderer->mentionedGroupIds(),
        );
    }

    /**
     * Builds the Markdown inserted into the editor when quoting a post:
     * existing quotes are removed (no quote pyramids), long content is
     * shortened, and anything the shortening left open is closed again.
     */
    /**
     * Plain text as Markdown that shows it just as it is, so that a name or
     * a title put into a message adds no formatting, link, tag, emoji or
     * mention of its own. Only what the parser would read as markup is
     * escaped: its inline signs, the start of a web address, and a sign that
     * would begin a heading, quote or list where the text starts a line.
     * Ordinary punctuation (hyphens, dots, quotes) stays as it is.
     */
    public static function escapeText(string $text): string
    {
        $text = preg_replace('/[\\\\`*_~|\[\]!@:<]/', '\\\\$0', $text) ?? $text;
        $text = preg_replace('/(?<![\p{L}\p{N}_\/@.\-])(www)\./iu', '$1\\\\.', $text) ?? $text;
        $text = preg_replace('/^([#>+=-])/', '\\\\$1', $text) ?? $text;
        return preg_replace('/^(\d+)([.)])/', '$1\\\\$2', $text) ?? $text;
    }

    public static function quote(string $source, string $username, int $postId, int $maxLength = 2000): string
    {
        $lines = explode("\n", Sanitizer::clean($source));
        [$matches] = BlockParser::scanTags($lines);

        $kept = [];
        $skipUntil = -1;
        foreach ($lines as $i => $line) {
            if ($i <= $skipUntil) {
                continue;
            }
            if (isset($matches[$i]) && (BlockParser::openTag(trim($line))['tag'] ?? null) === 'quote') {
                $skipUntil = $matches[$i];
                continue;
            }
            $kept[] = $line;
        }

        $text = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $kept)) ?? '');
        if (self::length($text) > $maxLength) {
            $cut = grapheme_substr($text, 0, max(1, $maxLength)) ?: mb_substr($text, 0, max(1, $maxLength));
            $boundary = max((int) strrpos($cut, "\n"), (int) strrpos($cut, ' '));
            if ($boundary > (int) (strlen($cut) * 0.8)) {
                $cut = substr($cut, 0, $boundary);
            }
            $text = rtrim($cut) . ' …';
        }
        $text = self::repairBlocks($text);

        $name = trim(str_replace(['"', '[', ']', "\n", "\r"], '', $username));
        $source = $postId > 0 ? ' post=' . $postId : '';
        $open = $name !== '' ? '[quote="' . $name . '"' . $source . ']' : '[quote' . $source . ']';
        return $open . "\n" . $text . "\n[/quote]\n";
    }

    /**
     * Closes an unterminated code fence, closes spoilers cut by truncation,
     * and neutralises stray tags that would otherwise pair with the
     * surrounding [quote]…[/quote].
     */
    private static function repairBlocks(string $text): string
    {
        $lines = explode("\n", $text);

        $fence = null;
        foreach ($lines as $line) {
            if ($fence === null) {
                $fence = BlockParser::fenceOpen($line);
            } elseif (BlockParser::closesFence($line, $fence)) {
                $fence = null;
            }
        }
        if ($fence !== null) {
            $lines[] = str_repeat($fence['char'], $fence['length']);
        }

        [, $unmatched, $strayClosers] = BlockParser::scanTags($lines);
        foreach ($strayClosers as $index) {
            $lines[$index] = '\\' . ltrim($lines[$index]);
        }
        $closers = 0;
        foreach ($unmatched as $index => $tag) {
            if ($tag === 'spoiler') {
                $closers++;
            } else {
                $lines[$index] = '\\' . ltrim($lines[$index]);
            }
        }
        for ($k = 0; $k < $closers; $k++) {
            $lines[] = '[/spoiler]';
        }
        return implode("\n", $lines);
    }

    private static function length(string $text): int
    {
        $length = grapheme_strlen($text);
        return is_int($length) ? $length : mb_strlen($text);
    }
}
