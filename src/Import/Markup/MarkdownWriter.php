<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

use Closure;
use Inferno\Formatter\Internal\Emoji;

/**
 * Writes a MarkupNode tree as the board's Markdown+: what Markdown can say
 * (bold, italics, strike-through, links, images, code, lists, tables,
 * headings) in Markdown, quotes and spoilers as [quote]/[spoiler] blocks,
 * attachments as [attach=id], videos as a link on a line of its own. Mere
 * looks (colours, sizes, fonts, alignment, underlining) give way to plain
 * text. Text is escaped wherever Markdown would read it as mark-up, so it
 * shows exactly as it did.
 */
final class MarkdownWriter
{
    /** Smilies of phpBB, MyBB and SMF as the emoji they stand for. */
    public const array SMILIES = [
        ':)' => '🙂', ':-)' => '🙂', ':D' => '😀', ':-D' => '😀', ';)' => '😉', ';-)' => '😉', ':(' => '🙁', ':-(' => '🙁',
        ':o' => '😮', ':O' => '😮', ':-o' => '😮', ':P' => '😛', ':p' => '😛', ':-P' => '😛', '8)' => '😎', '8-)' => '😎',
        ':?' => '😕', ':-?' => '😕', ':x' => '😠', ':-x' => '😠', ':|' => '😐', ':-|' => '😐', ":'(" => '😢', '>:(' => '😠',
        ':lol:' => '😂', ':oops:' => '😳', ':cry:' => '😢', ':evil:' => '😈', ':twisted:' => '😈', ':roll:' => '🙄',
        ':wink:' => '😉', ':!:' => '❗', ':?:' => '❓', ':idea:' => '💡', ':arrow:' => '➡️', ':mrgreen:' => '😁',
        ':geek:' => '🤓', ':ugeek:' => '🤓', ':shock:' => '😲', ':angel:' => '😇', ':cool:' => '😎', ':huh:' => '😕',
        ':rolleyes:' => '🙄', ':angry:' => '😠', ':sad:' => '🙁', ':smile:' => '🙂', ':biggrin:' => '😀',
        ':tongue:' => '😛', ':blush:' => '😊', ':sleepy:' => '😴', ':dodgy:' => '😒', ':exclamation:' => '❗',
        ':heart:' => '❤️', ':undecided:' => '😕', ':confused:' => '😕', ':cheesy:' => '😁', ':grin:' => '😁',
        ':kiss:' => '😘', ':embarrassed:' => '😳', ':-[' => '😳', ':-*' => '😘', '::)' => '🙄', ':-X' => '🤐',
        '^-^' => '😊', '>:D' => '😈', ':shy:' => '😊', ':@' => '😠', ':s' => '😕', ':S' => '😕', ':-/' => '😕', ':sick:' => '🤢',
        ';D' => '😁', '???' => '😕', ':-\\' => '😕', ':))' => '😆', 'O:-)' => '😇', 'C:-)' => '👮',
        ':eek:' => '😮', ':mad:' => '😠', ':razz:' => '😛', ':???:' => '😕', ':surprised:' => '😮', ':neutral:' => '😐',
    ];

    /** Typed smilies that are unmistakable in running text (no "8)" in "(item 8)"). */
    public const array TEXT_SMILIES = [':)', ':-)', ':D', ':-D', ';)', ';-)', ':(', ':-(', ':P', ':-P', ":'(", ':lol:', ':cry:', ':oops:', ':roll:', ':wink:', ':cool:', ':rolleyes:', ':angry:', ':sad:', ':smile:', ':biggrin:', ':tongue:', ':blush:', ':huh:', ':shock:', ':heart:', ':confused:', ':undecided:', ':dodgy:', ':sleepy:', ':cheesy:', ':grin:', ':kiss:', ':embarrassed:', ':shy:', ':@', ':s', ':S', ':-/', ':sick:', ':angel:', ':idea:', ':exclamation:', ':arrow:'];

    /** Around an emoji of the board's own (":campfire:"), so that nothing in its name is escaped, until the end. */
    private const string EMOJI_START = "\x02";
    private const string EMOJI_END = "\x03";

    /** @var list<string> code blocks, kept out of the way until the end */
    private array $verbatim = [];

    /** Matches the typed smilies to turn into emoji, longest first; null for none. */
    private readonly ?string $smileyPattern;

    /**
     * @param (Closure(int): ?int)|null $quotedPost the board's id of a quoted post, from the source's
     * @param (Closure(array<string, string>, string): ?int)|null $attachment the board's id of an
     *        attachment referred to in the text (by the tag's attributes and content)
     * @param list<string> $textSmilies typed smilies to turn into emoji (for markup that keeps them as
     *        text), from the codes SMILIES or $ownSmilies know: ":name:" anywhere, others at the start of
     *        a line or after a space, and before a space, the end or punctuation
     * @param (Closure(string, string): ?string)|null $member the board's name of a member referred to
     *        by the source's id and the name the text gives ([member=5]Name[/member]), for a mention
     * @param array<string, string> $ownSmilies what stands here for the old forum's smilies: typed code =>
     *        an emoji, or ":name:" of one of the board's own
     */
    public function __construct(
        private readonly ?Closure $quotedPost = null,
        private readonly ?Closure $attachment = null,
        array $textSmilies = [],
        private readonly ?Closure $member = null,
        private readonly array $ownSmilies = [],
    ) {
        $codes = array_values(array_filter(array_unique($textSmilies), fn (string $code): bool => $this->smiley($code) !== null));
        usort($codes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        $named = array_filter($codes, static fn (string $code): bool => preg_match('/^:[^\s:]+:$/', $code) === 1);
        $patterns = [];
        if ($named !== []) {
            $patterns[] = self::anyOf($named);
        }
        if (count($named) < count($codes)) {
            $patterns[] = '(?<=^|\s)' . self::anyOf(array_diff($codes, $named)) . '(?=$|\s|[.,!?])';
        }
        $this->smileyPattern = $patterns === [] ? null : '/' . implode('|', $patterns) . '/u';
    }

    /** The emoji a smiley's code stands for on any board: of SMILIES, or by its name (":beer:"). */
    public static function emoji(string $code): ?string
    {
        return self::SMILIES[$code] ?? (preg_match('/^:([^\s:]+):$/', $code, $m) === 1 ? Emoji::MAP[$m[1]] ?? null : null);
    }

    /**
     * What stands for a smiley in text for this class to write, for markup
     * that is resolved before it becomes a tree.
     *
     * @param array<string, string> $ownSmilies as for the constructor
     */
    public static function smileyIn(string $code, array $ownSmilies): ?string
    {
        $emoji = $ownSmilies[$code] ?? self::emoji($code);
        return $emoji !== null && str_starts_with($emoji, ':') ? self::EMOJI_START . $emoji . self::EMOJI_END : $emoji;
    }

    /** Text without the marks smileyIn() leaves around the board's own emoji, where no Markdown is wanted. */
    public static function withoutMarks(string $text): string
    {
        return str_replace([self::EMOJI_START, self::EMOJI_END], '', $text);
    }

    private function smiley(string $code): ?string
    {
        return self::smileyIn($code, $this->ownSmilies);
    }

    /**
     * @param array<int, string> $codes
     */
    private static function anyOf(array $codes): string
    {
        return '(?:' . implode('|', array_map(static fn (string $code): string => preg_quote($code, '/'), $codes)) . ')';
    }

    public function write(MarkupNode $root): string
    {
        $this->verbatim = [];
        $markdown = $this->render($root->children, false);
        $markdown = preg_replace('/[ \t]+$/m', '', $markdown) ?? $markdown;
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
        // The board's own emoji are read after a space, not right after a word ("Cheers:beer:").
        $markdown = preg_replace('/(?<=[\p{L}\p{N}:])' . self::EMOJI_START . '/u', ' ', $markdown) ?? $markdown;
        return $this->restore(trim(self::withoutMarks($markdown), "\n"));
    }

    /**
     * @param list<MarkupNode|string> $children
     */
    private function render(array $children, bool $inLink): string
    {
        $out = '';
        foreach ($children as $child) {
            $out .= is_string($child) ? $this->text($child) : $this->node($child, $inLink);
        }
        return $out;
    }

    private function node(MarkupNode $node, bool $inLink): string
    {
        return match ($node->tag) {
            'b', 'strong' => $this->wrap('**', $node, $inLink),
            'i', 'em' => $this->wrap('*', $node, $inLink),
            's', 'strike', 'del' => $this->wrap('~~', $node, $inLink),
            'url', 'iurl', 'ftp' => $this->link($node, $inLink),
            'email' => $this->email($node, $inLink),
            'img' => $this->image($node),
            'quote' => $this->quote($node),
            'code', 'php', 'pre' => $this->codeBlock($node),
            'icode', 'c', 'tt' => self::inlineCode($node->text()),
            'noparse', 'nobbc', 'html' => $this->text($node->text()),
            'list' => $this->listBlock($node),
            'hr' => "\n\n---\n\n",
            'br' => "\n",
            'spoiler', 'hide' => $this->spoiler($node),
            'youtube', 'video', 'media', 'flash' => $this->media($node),
            'table' => $this->table($node),
            'tr' => $this->render($node->children, $inLink) . "\n",
            'td', 'th' => $this->render($node->children, $inLink) . ' ',
            'attachment', 'attach', 'attachimg', 'attachurl', 'attachmini', 'attachthumb' => $this->attachment($node),
            'emoticon' => $this->smiley(trim($node->text())) ?? $this->text($node->text()),
            'me' => '*' . $this->text($node->attribute('default')) . '* ' . $this->render($node->children, $inLink),
            'member' => $this->mention($node, $inLink),
            'time' => $this->time($node, $inLink),
            'heading', 'h1', 'h2', 'h3' => "\n\n## " . trim(str_replace("\n", ' ', $this->render($node->children, $inLink))) . "\n\n",
            'h4', 'h5', 'h6' => "\n\n### " . trim(str_replace("\n", ' ', $this->render($node->children, $inLink))) . "\n\n",
            'ispoiler' => $this->wrap('||', $node, $inLink),
            'center', 'left', 'right', 'align', 'justify', 'indent', 'rtl', 'ltr' => "\n" . trim($this->render($node->children, $inLink), "\n") . "\n",
            // Looks Markdown has no words for (underline, colour, size, font, …): the text stays.
            default => $this->render($node->children, $inLink),
        };
    }

    private function wrap(string $marker, MarkupNode $node, bool $inLink): string
    {
        $inner = $this->render($node->children, $inLink);
        // Emphasis cannot span paragraphs or hold blocks: each paragraph of text gets its own.
        $parts = preg_split("/(\n{2,})/", $inner, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$inner];
        $out = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1 || trim($part) === '' || self::isBlock($part)) {
                $out .= $part;
                continue;
            }
            if (preg_match('/^(\s*)(.*?)(\s*)$/s', $part, $m) !== 1) {
                $out .= $part;
                continue;
            }
            $out .= $m[1] . $marker . $m[2] . $marker . $m[3];
        }
        return $out;
    }

    private function link(MarkupNode $node, bool $inLink): string
    {
        $content = trim($node->text());
        $href = trim($node->attribute('url', 'default'));
        if ($href === '') {
            $href = $content;
        }
        $href = str_starts_with($href, '//') ? 'https:' . $href : $href;
        if ($inLink || !self::isLinkable($href)) {
            return $this->render($node->children, $inLink);
        }
        // An e-mail address that links to itself is one as it stands.
        if (strncasecmp($href, 'mailto:', 7) === 0 && $content === substr($href, 7) && filter_var($content, FILTER_VALIDATE_EMAIL) !== false) {
            return $content;
        }
        $label = trim($this->render($node->children, true));
        if ($label === '' || $content === $href) {
            return preg_match('~^(?:https?://|www\.)~i', $href) === 1 && !preg_match('~[\s<>]~', $href)
                ? $href
                : '[' . $this->text($href) . '](' . self::destination($href) . ')';
        }
        return '[' . $label . '](' . self::destination($href) . ')';
    }

    private function email(MarkupNode $node, bool $inLink): string
    {
        $address = trim($node->attribute('email', 'default'));
        $address = $address !== '' ? $address : trim($node->text());
        if ($inLink || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return $this->render($node->children, $inLink);
        }
        $label = trim($this->render($node->children, true));
        return $label === '' || trim($node->text()) === $address ? $address : '[' . $label . '](mailto:' . $address . ')';
    }

    private function image(MarkupNode $node): string
    {
        $source = trim($node->attribute('src'));
        $source = $source !== '' ? $source : trim($node->text());
        if (preg_match('~^(?:https?:)?//~i', $source) !== 1) {
            return $this->text($source);
        }
        // What the picture shows, for those who do not see it; the name of its file says nothing.
        $words = self::label($node->attribute('alt'));
        $words = preg_match('/\.[a-z0-9]{2,5}$/i', $words) === 1 ? '' : $this->text($words);
        return '![' . $words . '](' . self::destination(str_starts_with($source, '//') ? 'https:' . $source : $source) . ')';
    }

    private function quote(MarkupNode $node): string
    {
        $author = self::label($node->attribute('author', 'default', 'name'));
        // SMF names the quoted message in a link: "msg=34" (2.1), "topic=12.msg34#msg34" (2.0); not "pmsg=".
        $source = (int) ($node->attribute('post_id', 'pid', 'post') ?: (preg_match('~(?<![a-z])msg=?(\d+)~i', $node->attribute('link'), $m) === 1 ? $m[1] : 0));
        $post = $source > 0 && $this->quotedPost !== null ? ($this->quotedPost)($source) : null;
        $open = '[quote' . ($author !== '' ? '="' . $author . '"' : '') . ($post !== null ? ' post=' . $post : '') . ']';
        return "\n\n" . $open . "\n" . trim($this->render($node->children, false), "\n") . "\n[/quote]\n\n";
    }

    private function spoiler(MarkupNode $node): string
    {
        $title = self::label($node->attribute('default', 'title'));
        $open = '[spoiler' . ($title !== '' ? '="' . $title . '"' : '') . ']';
        return "\n\n" . $open . "\n" . trim($this->render($node->children, false), "\n") . "\n[/spoiler]\n\n";
    }

    private function codeBlock(MarkupNode $node): string
    {
        $code = trim(str_replace(["\r\n", "\r"], "\n", $node->text()), "\n");
        $language = $node->tag === 'php' ? 'php' : strtolower(preg_replace('/[^a-z0-9+#_-]/i', '', $node->attribute('lang', 'default')) ?? '');
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max(3, ...array_map(static fn (string $run): int => strlen($run) + 1, $runs[0] ?: [''])));
        $this->verbatim[] = $fence . $language . "\n" . $code . "\n" . $fence;
        return "\n\n\x00" . (count($this->verbatim) - 1) . "\x00\n\n";
    }

    private static function inlineCode(string $code): string
    {
        $code = str_replace("\n", ' ', $code);
        if (trim($code) === '') {
            return '';
        }
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max(1, ...array_map(static fn (string $run): int => strlen($run) + 1, $runs[0] ?: [''])));
        $pad = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';
        return $fence . $pad . $code . $pad . $fence;
    }

    private function listBlock(MarkupNode $node): string
    {
        $type = strtolower($node->attribute('type', 'default'));
        $ordered = in_array($type, ['1', 'a', 'i', 'decimal', 'lower-alpha', 'upper-alpha', 'lower-roman', 'upper-roman'], true);
        $before = '';
        $items = [];
        foreach ($node->children as $child) {
            if ($child instanceof MarkupNode && $child->tag === 'li') {
                $item = trim($this->restore($this->render($child->children, false)), "\n ");
                // A list inside an item follows its text directly, keeping the list compact.
                $item = preg_replace("/\n{2,}(?=(?:- |\\d+\\. ))/", "\n", $item) ?? $item;
                if ($item !== '') {
                    $items[] = $item;
                }
            } elseif ($items === []) {
                // Words before the first item stand before the list.
                $before .= is_string($child) ? $this->text($child) : $this->node($child, false);
            }
        }
        if ($items === []) {
            return $before;
        }
        $lines = [];
        foreach ($items as $number => $item) {
            $marker = $ordered ? ($number + 1) . '. ' : '- ';
            $indent = str_repeat(' ', strlen($marker));
            $itemLines = explode("\n", $item);
            $lines[] = $marker . array_shift($itemLines);
            foreach ($itemLines as $line) {
                $lines[] = $line === '' ? '' : $indent . $line;
            }
        }
        return (trim($before) !== '' ? "\n\n" . trim($before) : '') . "\n\n" . implode("\n", $lines) . "\n\n";
    }

    private function media(MarkupNode $node): string
    {
        $url = trim($node->attribute('url'));
        $url = $url !== '' ? $url : trim($node->text());
        if (preg_match('~^[A-Za-z0-9_-]{11}$~', $url) === 1) {
            $url = 'https://www.youtube.com/watch?v=' . $url;
        }
        if (preg_match('~^https?://\S+$~i', $url) !== 1) {
            return $this->text($node->text());
        }
        // A link on a line of its own: the board offers it as a player, once the visitor agrees.
        return "\n\n" . $url . "\n\n";
    }

    private function table(MarkupNode $node): string
    {
        $rows = [];
        $simple = true;
        foreach ($node->children as $row) {
            if (!$row instanceof MarkupNode || $row->tag !== 'tr') {
                continue;
            }
            $cells = [];
            foreach ($row->children as $cell) {
                if ($cell instanceof MarkupNode && in_array($cell->tag, ['td', 'th'], true)) {
                    $content = trim($this->render($cell->children, false));
                    $simple = $simple && !str_contains($content, "\n");
                    $cells[] = $content;
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return $this->render($node->children, false);
        }
        if (!$simple) {
            return "\n\n" . implode("\n\n", array_map(static fn (array $cells): string => implode("\n", $cells), $rows)) . "\n\n";
        }
        $width = max(array_map(count(...), $rows));
        $lines = array_map(static fn (array $cells): string => '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |', $rows);
        // The first row is the header, and the line below it says so.
        array_splice($lines, 1, 0, ['|' . str_repeat(' --- |', $width)]);
        return "\n\n" . implode("\n", $lines) . "\n\n";
    }

    /** A member named by id ([member=5]Name[/member]): a mention of their name here, else the name as text. */
    private function mention(MarkupNode $node, bool $inLink): string
    {
        $name = !$inLink && $this->member !== null ? ($this->member)($node->attribute('default'), trim($node->text())) : null;
        if ($name === null || $name === '') {
            // A mention of someone who is not here: "\@", so it is no mention of whoever has that name here.
            $text = $this->render($node->children, $inLink);
            return !$inLink && str_starts_with($text, '@') ? '\\' . $text : $text;
        }
        return preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}_.\-]{0,48}[\p{L}\p{M}\p{N}])?$/u', $name) === 1 ? '@' . $name : '@"' . $name . '"';
    }

    /** A moment SMF stores as a Unix timestamp ([time]1700000000[/time]), as a date and time in UTC. */
    private function time(MarkupNode $node, bool $inLink): string
    {
        $value = trim($node->text());
        return ctype_digit($value) && strlen($value) <= 10 ? gmdate('Y-m-d H:i', (int) $value) . ' UTC' : $this->render($node->children, $inLink);
    }

    private function attachment(MarkupNode $node): string
    {
        $id = $this->attachment !== null ? ($this->attachment)($node->attributes, trim($node->text())) : null;
        return $id !== null ? '[attach=' . $id . ']' : $this->text($node->text());
    }

    private function text(string $text): string
    {
        if ($text === '') {
            return '';
        }
        // Web and e-mail addresses stay as they are, so the board can link them; so do its own emoji.
        $parts = preg_split('~(' . self::EMOJI_START . '[^' . self::EMOJI_END . ']*' . self::EMOJI_END . '|(?:https?|ftp)://[^\s<>\[\]"]+|www\.[a-z0-9-]+\.[^\s<>\[\]"]+|[\w.+-]+@[\w-]+(?:\.[\w-]+)+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $out = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $out .= $part;
                continue;
            }
            // Smilies are set aside first: their codes hold characters that are escaped below (":-[", ":-*").
            $smilies = [];
            if ($this->smileyPattern !== null) {
                $part = preg_replace_callback($this->smileyPattern, function (array $m) use (&$smilies): string {
                    $smilies[] = $this->smiley($m[0]) ?? $m[0];
                    return "\x01" . (count($smilies) - 1) . "\x01";
                }, $part) ?? $part;
            }
            $part = preg_replace('/([\\\\`*_~|\[\]])/', '\\\\$1', $part) ?? $part;
            // What would begin a heading, quote or list at the start of a line.
            $part = preg_replace('/(^|\n)([ \t]*)([#>+-])/', '$1$2\\\\$3', $part) ?? $part;
            $part = preg_replace('/(^|\n)([ \t]*\d{1,9})([.)])/', '$1$2\\\\$3', $part) ?? $part;
            $out .= $smilies === [] ? $part : (preg_replace_callback("/\x01(\d+)\x01/", static fn (array $m): string => $smilies[(int) $m[1]] ?? $m[0], $part) ?? $part);
        }
        return $out;
    }

    /** A quote's author or a spoiler's title, as the [quote]/[spoiler] line allows it. */
    private static function label(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', str_replace(['"', ']', '['], ["'", '', ''], $value)) ?? '');
        return mb_substr($value, 0, 100);
    }

    private static function isLinkable(string $href): bool
    {
        return $href !== '' && preg_match('~^(?:(?:https?|ftp)://|mailto:|www\.|/|\./|[a-z0-9_-]+\.php)~i', $href) === 1;
    }

    /** A link destination Markdown reads whole: no spaces or brackets inside. */
    private static function destination(string $url): string
    {
        return strtr($url, [' ' => '%20', '(' => '%28', ')' => '%29', '<' => '%3C', '>' => '%3E', "\n" => '']);
    }

    private static function isBlock(string $part): bool
    {
        return preg_match('~^(?:```|\x00\d+\x00|\[/?(?:quote|spoiler)|- |\d+\. |---|\||## )~', ltrim($part)) === 1;
    }

    private function restore(string $markdown): string
    {
        return preg_replace_callback("/\x00(\d+)\x00/", fn (array $m): string => $this->verbatim[(int) $m[1]] ?? '', $markdown) ?? $markdown;
    }
}
