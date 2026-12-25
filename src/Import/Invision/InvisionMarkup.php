<?php

declare(strict_types=1);

namespace Inferno\Import\Invision;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;

/**
 * Invision's texts as the board's Markdown. They are HTML its editor wrote,
 * with classes and attributes that say what is a quote, a spoiler, a member
 * or a file, and with placeholders for its own address and that of its
 * files. IP.Board 3 had BBCode among it.
 */
final readonly class InvisionMarkup
{
    /** What an image's address becomes while the text is read: a file, by its number here, and a smiley. */
    private const string FILE = 'attachment:';
    private const string SMILEY = 'emoticon:';

    /** BBCode of IP.Board 3 whose text stays, and what only it had. */
    private const string LOOKS = '~\[/?(?:background|acronym|indent|page|extract|member|entry|blog|showonly|optionalcode)\b[^\]\n]*\]~i';
    private const string CODE = '~\[(code|codebox|php|html|xml|sql|css|js)\b([^\]\n]*)\](.*?)\[/\1\]~is';

    /**
     * @param Closure(int): ?int $post a post there => here
     * @param Closure(int): ?string $member a member there => their name here
     * @param string $address where the forum was, without a slash at its end; '' when nobody knows
     * @param bool $codes whether BBCode is among the HTML
     * @param array<string, string> $smilies as for MarkdownWriter
     */
    public function __construct(
        private Closure $post,
        private Closure $member,
        private string $address,
        private bool $codes,
        private array $smilies,
    ) {
    }

    /**
     * @param array<array-key, int> $files the files of the post or message, by their numbers there, and by where they lie below its uploads => here
     * @param bool $conversation whether it is a message, whose quotes are of other messages, not posts
     */
    public function markdown(string $html, array $files = [], bool $conversation = false): string
    {
        return trim($html) === '' ? '' : new MarkdownWriter(
            quotedPost: $conversation ? null : $this->post,
            attachment: static fn (array $attributes, string $words): ?int => (int) ($attributes['id'] ?? 0) ?: null,
            // Typed ones were text there, but for IP.Board 3, which left some as they were typed.
            textSmilies: $this->codes ? array_keys($this->smilies) : [],
            member: fn (string $id, string $name): ?string => ctype_digit($id) ? ($this->member)((int) $id) : null,
            ownSmilies: $this->smilies,
        )->write($this->resolved($this->tree($html, $files)));
    }

    /** The words alone, in their lines. */
    public function plain(string $html): string
    {
        return trim(preg_replace(['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $this->tree($html, [])->text()) ?? '');
    }

    /**
     * @param array<array-key, int> $files
     */
    private function tree(string $html, array $files): MarkupNode
    {
        // Inside attributes the placeholders may be escaped.
        $html = preg_replace(['~(?:&lt;|<)___base_url___(?:&gt;|>)/?~', '~(?:&lt;|<)fileStore\.[\w.]+(?:&gt;|>)/?~'], ["{$this->address}/", "{$this->address}/uploads/"], $html) ?? $html;
        if ($this->codes && str_contains($html, '[')) {
            $html = preg_replace_callback(self::CODE, static function (array $m): string {
                $language = strtolower($m[1]);
                return '<pre' . (in_array($language, ['code', 'codebox'], true) ? '' : " class=\"lang-{$language}\"") . '>' . trim($m[3], "\r\n") . '</pre>';
            }, $html) ?? $html;
            $html = CodesInHtml::outsideCode($html, fn (string $part): string => CodesInHtml::asHtml($this->ownCodes($part)));
        }
        return new HtmlParser(breaks: false, prepare: fn (HTMLDocument $document) => $this->prepare($document, $files))->parse($html);
    }

    /** What IP.Board 3 had beyond the BBCode everybody has. */
    private function ownCodes(string $html): string
    {
        $html = preg_replace(self::LOOKS, '', $html) ?? $html;
        // An arrow that led to the quoted post.
        $html = preg_replace('~\[snapback\]\s*\d+\s*\[/snapback\]~i', '', $html) ?? $html;
        $html = preg_replace('~\[attachment=(\d{1,18}):[^\]\n]*\]~i', '<img data-fileid="$1" src="">', $html) ?? $html;
        $html = preg_replace_callback('~\[(topic|post)=([^\]\n]*)\](.*?)\[/\1\]~is', function (array $m): string {
            $number = preg_match('/\d{1,18}/', $m[2], $of) === 1 ? $of[0] : '0';
            return '<a href="' . htmlspecialchars("{$this->address}/index.php?" . (strtolower($m[1]) === 'topic' ? "showtopic={$number}" : "app=forums&module=forums&section=findpost&pid={$number}"), ENT_QUOTES) . "\">{$m[3]}</a>";
        }, $html) ?? $html;
        return preg_replace_callback('~\[(media|twitter|sharedmedia)\b([^\]\n]*)\](?:\s*([^\[\s]+?)\s*\[/\1\])?~i', static function (array $m): string {
            $value = $m[3] ?? '';
            return match (true) {
                strtolower($m[1]) === 'twitter' && preg_match('/^\w{1,30}$/', $value) === 1 => "<a href=\"https://x.com/{$value}\">@{$value}</a>",
                preg_match('~^https?://~i', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === 1 => "<iframe src=\"{$value}\"></iframe>",
                default => $value,
            };
        }, $html) ?? $html;
    }

    /**
     * Says in words HtmlParser knows what the editor said in its own.
     *
     * @param array<array-key, int> $files
     */
    private function prepare(HTMLDocument $document, array $files): void
    {
        foreach ($document->querySelectorAll('img') as $image) {
            // Shown once the reader comes to it; until then, an empty picture is in its place.
            $later = trim((string) $image->getAttribute('data-src'));
            if ($later !== '') {
                $image->setAttribute('src', $later);
            }
            $class = (string) $image->getAttribute('class');
            if ($image->hasAttribute('data-emoticon') || str_contains($class, 'bbc_emoticon') || str_contains($class, 'ipsEmoji')) {
                $image->setAttribute('src', self::SMILEY);
                $image->setAttribute('alt', trim((string) $image->getAttribute('title')) ?: trim((string) $image->getAttribute('alt')));
            }
        }
        foreach ($document->querySelectorAll('a[data-fileid], a.ipsAttachLink, a[href*="attachment.php?id="], a[href*="attach_id="], img[data-fileid], a[href*="/uploads/"], img[src*="/uploads/"]') as $element) {
            $this->file($element, $files, $document);
        }
        foreach ($document->querySelectorAll('a[data-mentionid]') as $mention) {
            $mention->setAttribute('class', 'mention');
            $mention->setAttribute('data-userid', (string) $mention->getAttribute('data-mentionid'));
            $mention->setAttribute('data-username', trim((string) $mention->textContent));
        }
        foreach ($document->querySelectorAll('.ipsSpoiler, .bbc_spoiler') as $spoiler) {
            $spoiler->setAttribute('class', 'spoiler');
        }
        foreach ($document->querySelectorAll('.ipsQuote_citation, .ipsSpoiler_header, .spoiler_title, blockquote > p.citation, blockquote > cite') as $line) {
            $line->remove();
        }
        foreach ($document->querySelectorAll('pre[class*="_lang-"]') as $code) {
            $code->setAttribute('class', str_replace(['_lang-auto', '_lang-'], ['', 'lang-'], (string) $code->getAttribute('class')));
        }
        foreach ($document->querySelectorAll('blockquote') as $quote) {
            $of = static fn (string $name): string => trim((string) $quote->getAttribute("data-{$name}"));
            $quote->setAttribute('rel', $of('ipsquote-username') ?: $of('author') ?: (string) $quote->getAttribute('rel'));
            // Comments of its other applications have numbers of their own.
            if (in_array($of('ipsquote-contentapp'), ['', 'forums'], true)) {
                $quote->setAttribute('data-from', $of('ipsquote-contentcommentid') ?: $of('cid') ?: $of('from'));
            }
        }
        foreach ($document->querySelectorAll('iframe') as $frame) {
            $this->frame($frame, $document);
        }
    }

    /**
     * A link to one of the forum's files, or an image it shows.
     *
     * @param array<array-key, int> $files
     */
    private function file(Element $element, array $files, HTMLDocument $document): void
    {
        $isLink = strtolower($element->localName) === 'a';
        $address = trim((string) $element->getAttribute($isLink ? 'href' : 'src'));
        $number = (int) $element->getAttribute('data-fileid');
        if ($number === 0 && preg_match('~(?:attachment\.php\?id=|[?&]attach_id=)(\d{1,18})~', $address, $m) === 1) {
            $number = (int) $m[1];
        }
        // An image that leads to its larger self is one image.
        $number = $number ?: (int) ($isLink ? $element->querySelector('img[data-fileid]')?->getAttribute('data-fileid') : 0);
        $file = $files[$number] ?? (preg_match('~/uploads/([^?#]+)~', $address, $m) === 1 ? $files[rawurldecode($m[1])] ?? null : null);
        if ($file !== null && $element->parentNode !== null) {
            $image = $document->createElement('img');
            $image->setAttribute('src', self::FILE . $file);
            $element->replaceWith($image);
        } elseif ($file === null && $number > 0 && $isLink && !str_contains($address, '/uploads/')) {
            // The old address of a file that is gone leads nowhere.
            $element->removeAttribute('href');
        }
    }

    /** Something from elsewhere, shown by a page of the forum's own that has its address; or one of the forum's own topics. */
    private function frame(Element $frame, HTMLDocument $document): void
    {
        $address = trim((string) $frame->getAttribute('src')) ?: trim((string) $frame->getAttribute('data-embed-src')) ?: trim((string) $frame->getAttribute('data-src'));
        if (preg_match('~[?&]controller=embed\b.*?[?&]url=([^&]+)~', $address, $m) === 1) {
            $frame->setAttribute('src', preg_match('~^https?%3A~i', $m[1]) === 1 ? rawurldecode($m[1]) : $m[1]);
            return;
        }
        if (!$frame->hasAttribute('data-embedcontent')) {
            $frame->setAttribute('src', $address);
            return;
        }
        $address = preg_match('~^([^?#]+)\?.*?\b(?:comment|embedComment)=(\d{1,18})~', $address, $m) === 1 ? "{$m[1]}?do=findComment&comment={$m[2]}" : (explode('?', $address)[0]);
        $link = $document->createElement('a');
        $link->setAttribute('href', $address);
        $link->textContent = $address;
        $paragraph = $document->createElement('p');
        $paragraph->append($link);
        $frame->replaceWith($paragraph);
    }

    private function resolved(MarkupNode $node): MarkupNode
    {
        $source = $node->attribute('src');
        if ($node->tag === 'img' && str_starts_with($source, self::FILE)) {
            return new MarkupNode('attachment', ['id' => substr($source, strlen(self::FILE))]);
        }
        if ($node->tag === 'img' && $source === self::SMILEY) {
            $smiley = new MarkupNode('emoticon');
            $smiley->append($node->attribute('alt'));
            return $smiley;
        }
        if ($node->tag === 'mention') {
            $member = new MarkupNode('member', ['default' => $node->attribute('member')]);
            $member->append($node->attribute('name'));
            return $member;
        }
        $copy = match ($node->tag) {
            'quote' => new MarkupNode('quote', ['author' => $node->attribute('author'), 'post' => preg_match('/^\d{1,18}$/', $node->attribute('from')) === 1 ? $node->attribute('from') : ''], $node->source),
            default => new MarkupNode($node->tag, $node->attributes, $node->source),
        };
        foreach ($node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->resolved($child));
        }
        return $copy;
    }
}
