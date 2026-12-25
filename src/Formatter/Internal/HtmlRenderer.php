<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

use Inferno\Formatter\AttachmentRef;
use Inferno\Formatter\ExternalImages;
use Inferno\Formatter\FormatOptions;
use Inferno\User\GroupMention;
use Inferno\User\UserSummary;

/**
 * Renders the AST to HTML.
 *
 * Every piece of text is escaped here and every URL passes the URL policy;
 * the only markup ever produced is the fixed set of elements and attributes
 * written in this class (plus the token spans of SyntaxHighlighter). No
 * inline styles, no event handlers, no ids.
 *
 * Blocks with a side (lists, quotations, spoilers, tables) say that their
 * first letters decide where it is: on the right for Arabic and Hebrew.
 * Paragraphs do the same through the stylesheet. Code always runs from left
 * to right.
 *
 * @internal
 */
final class HtmlRenderer
{
    private const int MAX_INLINE_DEPTH = 32;
    private const string ESCAPE = 'UTF-8';

    /** @var array<int, true> */
    private array $mentioned = [];
    /** @var array<int, true> */
    private array $mentionedGroups = [];
    /** @var array<int, true> */
    private array $quoted = [];
    /** @var array<int, true> */
    private array $attachments = [];
    private int $linkCount = 0;
    private int $quoteDepth = 0;
    private int $linkDepth = 0;
    /** Inside lists and quotations, where links get no cards. */
    private int $nested = 0;
    private int $highlightBudget = SyntaxHighlighter::MESSAGE_BUDGET;

    /**
     * @param array<string, UserSummary> $mentions keyed by mb_strtolower(name)
     * @param array<string, GroupMention> $groups names that are a group's, keyed the same way
     */
    public function __construct(
        private readonly FormatOptions $options,
        private readonly UrlPolicy $urls,
        private readonly array $mentions,
        private readonly array $groups = [],
    ) {
    }

    public function render(Node $document): string
    {
        return $this->blocks($document, false);
    }

    /** @return list<int> */
    public function mentionedUserIds(): array
    {
        return array_keys($this->mentioned);
    }

    /** @return list<int> */
    public function mentionedGroupIds(): array
    {
        return array_keys($this->mentionedGroups);
    }

    /** @return list<int> */
    public function quotedPostIds(): array
    {
        return array_keys($this->quoted);
    }

    /** @return list<int> */
    public function attachmentIds(): array
    {
        return array_keys($this->attachments);
    }

    public function linkCount(): int
    {
        return $this->linkCount;
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, self::ESCAPE);
    }

    // ---------------------------------------------------------------------
    // Blocks
    // ---------------------------------------------------------------------

    private function blocks(Node $parent, bool $tight): string
    {
        $parts = [];
        for ($child = $parent->firstChild; $child !== null; $child = $child->next) {
            $parts[] = $this->block($child, $tight);
        }
        return implode("\n", $parts);
    }

    private function block(Node $node, bool $tight): string
    {
        return match ($node->type) {
            NodeType::Paragraph => $tight ? $this->inlines($node, 0) : $this->paragraph($node),
            NodeType::Heading => $this->heading($node),
            NodeType::BulletList, NodeType::OrderedList => $this->listBlock($node),
            NodeType::Blockquote => $this->blockquote($node),
            NodeType::CodeBlock => $this->codeBlock($node),
            NodeType::Rule => '<hr>',
            NodeType::Table => $this->table($node),
            NodeType::Quote => $this->quote($node),
            NodeType::Spoiler => $this->spoiler($node),
            default => '',
        };
    }

    /**
     * A paragraph. A link with a line to itself is a paragraph of its own,
     * marked with what may take its place when the message is shown.
     */
    private function paragraph(Node $node): string
    {
        $html = [];
        $text = [];
        foreach ($this->options->inline ? [] : self::lines($node) as $line) {
            $marks = $this->marks($line);
            if ($marks === '') {
                $text[] = $line;
                continue;
            }
            if ($text !== []) {
                $html[] = '<p>' . $this->joined($text) . '</p>';
                $text = [];
            }
            $html[] = '<p' . $marks . '>' . $this->inline($line[0], 0) . '</p>';
        }
        if ($html === []) {
            return '<p>' . $this->inlines($node, 0) . '</p>';
        }
        if ($text !== []) {
            $html[] = '<p>' . $this->joined($text) . '</p>';
        }
        return implode("\n", $html);
    }

    /**
     * What stands on each line of a paragraph; white space around a link does not count.
     *
     * @return list<list<Node>>
     */
    private static function lines(Node $paragraph): array
    {
        $lines = [];
        $line = [];
        foreach ([...$paragraph->children(), null] as $child) {
            if ($child !== null && $child->type !== NodeType::LineBreak) {
                $line[] = $child;
                continue;
            }
            $written = array_values(array_filter($line, static fn (Node $node): bool => $node->type !== NodeType::Text || trim($node->literal) !== ''));
            $lines[] = count($written) === 1 ? $written : $line;
            $line = [];
        }
        return $lines;
    }

    /** @param list<list<Node>> $lines */
    private function joined(array $lines): string
    {
        return implode('<br>', array_map(fn (array $line): string => implode('', array_map(
            fn (Node $node): string => $node->type === NodeType::Text ? self::escape($node->literal) : $this->inline($node, 0),
            $line,
        )), $lines));
    }

    /**
     * What a link on a line of its own may become when the message is shown:
     * a card (LinkCards), for an address without a text of its own or angle
     * brackets, or a player that loads once the visitor agrees (MessageHtml),
     * for a link to media. '' for any other line.
     *
     * @param list<Node> $line
     */
    private function marks(array $line): string
    {
        $link = $line[0] ?? null;
        if (count($line) !== 1 || $link?->type !== NodeType::Link) {
            return '';
        }
        $isCard = $this->nested === 0 && $link->attrBool('bare') && $this->urls->link($link->attrString('dest')) !== null;
        return ($isCard ? ' data-link-card' : '') . $this->media($link);
    }

    /** Attributes that name the media a link leads to; '' if there is none the board knows how to play. */
    private function media(Node $link): string
    {
        if (!$this->options->allowImages) {
            return '';
        }
        $destination = $link->attrString('dest');
        $url = $this->urls->link($link->attrBool('autolink') ? $destination : UrlPolicy::decode($destination));
        $media = $url !== null && !$url['internal'] ? MediaEmbed::match($url['href']) : null;
        return $media === null ? '' : ' data-embed="' . $media['provider'] . '" data-embed-id="' . self::escape($media['id']) . '"'
            . ($media['start'] > 0 ? ' data-embed-start="' . $media['start'] . '"' : '');
    }

    private function blockquote(Node $node): string
    {
        $this->nested++;
        $body = $this->blocks($node, false);
        $this->nested--;
        return "<blockquote dir=\"auto\">\n" . $body . "\n</blockquote>";
    }

    private function heading(Node $node): string
    {
        $tag = 'h' . min(5, 2 + $node->attrInt('level', 1));
        return "<{$tag}>" . $this->inlines($node, 0) . "</{$tag}>";
    }

    private function listBlock(Node $node): string
    {
        $tight = $node->attrBool('tight', true);
        if ($node->type === NodeType::OrderedList) {
            $start = $node->attrInt('start', 1);
            $open = $start !== 1 ? '<ol start="' . $start . '" dir="auto">' : '<ol dir="auto">';
            $close = '</ol>';
        } else {
            $open = '<ul dir="auto">';
            $close = '</ul>';
        }

        $items = [];
        $this->nested++;
        for ($item = $node->firstChild; $item !== null; $item = $item->next) {
            $items[] = $item->attrBool('task')
                ? '<li class="task-item">' . $this->taskItem($item, $tight) . '</li>'
                : '<li>' . $this->blocks($item, $tight) . '</li>';
        }
        $this->nested--;
        return $open . "\n" . implode("\n", $items) . "\n" . $close;
    }

    /**
     * The box of a task is labelled by the item's first line, so that screen
     * readers announce it as "done item, checkbox, checked" rather than as a
     * nameless checkbox. A first block that is not text leaves it unlabelled.
     */
    private function taskItem(Node $item, bool $tight): string
    {
        $box = '<input type="checkbox" disabled' . ($item->attrBool('checked') ? ' checked' : '') . '>';
        $first = $item->firstChild;
        if ($first === null || $first->type !== NodeType::Paragraph || (!$tight && array_any(self::lines($first), fn (array $line): bool => $this->marks($line) !== ''))) {
            return $box . ' ' . $this->blocks($item, $tight);
        }
        $label = '<label>' . $box . ' ' . $this->inlines($first, 0) . '</label>';
        $parts = [$tight ? $label : '<p>' . $label . '</p>'];
        for ($child = $first->next; $child !== null; $child = $child->next) {
            $parts[] = $this->block($child, $tight);
        }
        return implode("\n", $parts);
    }

    private function codeBlock(Node $node): string
    {
        $lang = $node->attrString('lang');
        $attributes = $lang !== '' ? ' class="language-' . self::escape($lang) . '" data-lang="' . self::escape($lang) . '"' : '';
        if ($node->literal === '') {
            return "<pre tabindex=\"0\" dir=\"ltr\"><code{$attributes}></code></pre>";
        }
        $code = null;
        if ($lang !== '' && strlen($node->literal) <= $this->highlightBudget) {
            $code = SyntaxHighlighter::highlight($node->literal, $lang);
            if ($code !== null) {
                $this->highlightBudget -= strlen($node->literal);
            }
        }
        // Focusable, so that a keyboard can scroll lines wider than the screen.
        return "<pre tabindex=\"0\" dir=\"ltr\"><code{$attributes}>" . ($code ?? self::escape($node->literal)) . "\n</code></pre>";
    }

    private function table(Node $node): string
    {
        $head = '';
        $body = [];
        for ($row = $node->firstChild; $row !== null; $row = $row->next) {
            $header = $row->attrBool('header');
            $tag = $header ? 'th' : 'td';
            $cells = '';
            for ($cell = $row->firstChild; $cell !== null; $cell = $cell->next) {
                $align = $cell->attrString('align');
                $class = $align !== '' ? ' class="align-' . $align . '"' : '';
                $cells .= "<{$tag}{$class}>" . $this->inlines($cell, 0) . "</{$tag}>";
            }
            if ($header) {
                $head = '<thead><tr>' . $cells . '</tr></thead>';
            } else {
                $body[] = '<tr>' . $cells . '</tr>';
            }
        }
        return '<div class="table-wrap"><table class="md-table" dir="auto">' . $head
            . ($body !== [] ? '<tbody>' . implode('', $body) . '</tbody>' : '')
            . '</table></div>';
    }

    private function quote(Node $node): string
    {
        $name = $node->attrString('name');
        $post = $node->attrNullableInt('post');
        $post = $post !== null && $post > 0 ? $post : null;

        if ($post !== null && $this->quoteDepth === 0) {
            $this->quoted[$post] = true;
        }

        $source = '';
        if ($name !== '') {
            // A name of its own direction, which says nothing about the quotation's.
            $label = '<bdi>' . self::escape($name) . '</bdi>';
            $url = null;
            if ($post !== null && $this->options->postUrl !== null) {
                $url = $this->urls->trusted(($this->options->postUrl)($post));
            }
            $source = '<div class="quote__source">'
                . ($url !== null ? '<a href="' . self::escape($url) . '" class="quote__link">' . $label . '</a>' : $label)
                . '</div>';
        }

        $this->quoteDepth++;
        $this->nested++;
        $body = $this->blocks($node, false);
        $this->nested--;
        $this->quoteDepth--;

        return '<blockquote class="quote" dir="auto"' . ($post !== null ? ' data-post-id="' . $post . '"' : '') . '>'
            . $source . '<div class="quote__body">' . $body . '</div></blockquote>';
    }

    private function spoiler(Node $node): string
    {
        $title = trim($node->attrString('title'));
        return '<details class="spoiler" dir="auto"><summary>' . self::escape($title !== '' ? $title : 'Spoiler') . '</summary>'
            . '<div class="spoiler__body">' . $this->blocks($node, false) . '</div></details>';
    }

    // ---------------------------------------------------------------------
    // Inlines
    // ---------------------------------------------------------------------

    private function inlines(Node $parent, int $depth): string
    {
        $html = '';
        $text = '';
        for ($child = $parent->firstChild; $child !== null; $child = $child->next) {
            if ($child->type === NodeType::Text) {
                $text .= $child->literal;
                continue;
            }
            if ($text !== '') {
                $html .= self::escape($text);
                $text = '';
            }
            $html .= $this->inline($child, $depth);
        }
        return $text !== '' ? $html . self::escape($text) : $html;
    }

    private function inline(Node $node, int $depth): string
    {
        // Beyond the nesting cap, wrappers are dropped and only their content kept.
        $wrap = $depth < self::MAX_INLINE_DEPTH;
        return match ($node->type) {
            NodeType::LineBreak => '<br>',
            NodeType::Code => '<code>' . self::escape($node->literal) . '</code>',
            NodeType::Strong => $wrap ? '<strong>' . $this->inlines($node, $depth + 1) . '</strong>' : $this->inlines($node, $depth + 1),
            NodeType::Emphasis => $wrap ? '<em>' . $this->inlines($node, $depth + 1) . '</em>' : $this->inlines($node, $depth + 1),
            NodeType::Strike => $wrap ? '<del>' . $this->inlines($node, $depth + 1) . '</del>' : $this->inlines($node, $depth + 1),
            NodeType::InlineSpoiler => $wrap
                ? '<span class="spoiler-inline" tabindex="0">' . $this->inlines($node, $depth + 1) . '</span>'
                : $this->inlines($node, $depth + 1),
            NodeType::Link => $this->link($node, $depth),
            NodeType::Image => $this->image($node),
            NodeType::Mention => $this->mention($node),
            NodeType::Attachment => $this->attachment($node),
            NodeType::Emoji => '<span data-emoji="' . $node->literal . '">:' . $node->literal . ':</span>',
            default => self::escape($node->literal),
        };
    }

    private function link(Node $node, int $depth): string
    {
        $autolink = $node->attrBool('autolink');
        $destination = $node->attrString('dest');
        $url = $this->urls->link($autolink ? $destination : UrlPolicy::decode($destination));

        if ($url === null || $this->linkDepth > 0) {
            return $this->inlines($node, $depth + 1);
        }

        $this->linkDepth++;
        $content = $this->inlines($node, $depth + 1);
        $this->linkDepth--;
        if ($content === '') {
            $content = self::escape($url['href']);
        }
        if (!$url['internal']) {
            $this->linkCount++;
        }

        $title = $node->attrNullableString('title');
        return '<a href="' . self::escape($url['href']) . '"' . $this->rel($url['internal'])
            . ($title !== null && $title !== '' ? ' title="' . self::escape($title) . '"' : '')
            . '>' . $content . '</a>';
    }

    private function image(Node $node): string
    {
        $destination = UrlPolicy::decode($node->attrString('dest'));
        $alt = TextRenderer::inlineText($node, $this->mentions);

        if (!$this->options->allowImages || $this->options->inline) {
            // Images are disabled here: offer a plain link instead.
            $url = $this->linkDepth > 0 ? null : $this->urls->link($destination);
            if ($url === null) {
                return self::escape($alt);
            }
            if (!$url['internal']) {
                $this->linkCount++;
            }
            return '<a href="' . self::escape($url['href']) . '"' . $this->rel($url['internal']) . '>'
                . self::escape($alt !== '' ? $alt : $url['href']) . '</a>';
        }

        $target = $this->urls->imageTarget($destination);
        if ($target === null) {
            return self::escape($alt);
        }
        $this->linkCount++;
        $title = $node->attrNullableString('title');
        $titleAttribute = $title !== null && $title !== '' ? ' title="' . self::escape($title) . '"' : '';
        $mode = $target['internal'] ? ExternalImages::Direct : $this->options->externalImages;
        if ($mode === ExternalImages::Proxy && $this->options->imageProxy === null) {
            $mode = ExternalImages::Links;
        }

        switch ($mode) {
            case ExternalImages::Links:
                if ($this->linkDepth > 0) {
                    return self::escape($alt);
                }
                return '<a href="' . self::escape($target['href']) . '"' . $this->rel(false) . $titleAttribute . '>'
                    . self::escape($alt !== '' ? $alt : $target['href']) . '</a>';
            case ExternalImages::Consent:
                // The browser offers to load it from the other site; inside a link only for sites the reader allowed always.
                $data = ' data-image="' . self::escape($target['href']) . '" data-image-host="' . self::escape($target['host']) . '"'
                    . ($alt !== '' ? ' data-image-alt="' . self::escape($alt) . '"' : '') . $titleAttribute;
                if ($this->linkDepth > 0) {
                    return '<span class="ext-image ext-image--linked"' . $data . '>' . self::escape($alt) . '</span>';
                }
                return '<span class="ext-image"' . $data . '><a href="' . self::escape($target['href']) . '"' . $this->rel(false) . '>'
                    . self::escape($alt !== '' ? $alt : $target['href']) . '</a></span>';
            case ExternalImages::Proxy:
                $proxy = $this->options->imageProxy ?? throw new \LogicException('Checked above.');
                return '<img src="' . self::escape($proxy($target['href'])) . '" alt="' . self::escape($alt) . '"'
                    . $titleAttribute . ' loading="lazy" decoding="async">';
            case ExternalImages::Direct:
                return '<img src="' . self::escape($target['href']) . '" alt="' . self::escape($alt) . '"'
                    . $titleAttribute . ' loading="lazy" decoding="async" referrerpolicy="no-referrer">';
        }
    }

    private function mention(Node $node): string
    {
        $name = mb_strtolower($node->attrString('name'));
        $user = $this->mentions[$name] ?? null;
        $group = $this->groups[$name] ?? null;
        if ($user === null && $group instanceof GroupMention && $this->linkDepth === 0) {
            return $this->groupMention($group);
        }
        if (!$user instanceof UserSummary || $this->linkDepth > 0) {
            return self::escape($node->literal);
        }
        if ($this->quoteDepth === 0) {
            $this->mentioned[$user->id] = true;
        }

        $label = self::escape('@' . $user->username);
        $url = null;
        if ($this->options->memberUrl !== null) {
            $url = $this->urls->trusted(($this->options->memberUrl)($user));
        }
        return $url !== null
            ? '<a class="mention" href="' . self::escape($url) . '" data-user-id="' . $user->id . '">' . $label . '</a>'
            : '<span class="mention" data-user-id="' . $user->id . '">' . $label . '</span>';
    }

    /** "@name" of a group: its members are alerted (outside quotes), and it links to their list. */
    private function groupMention(GroupMention $group): string
    {
        if ($this->quoteDepth === 0) {
            $this->mentionedGroups[$group->id] = true;
        }
        $label = self::escape('@' . $group->name);
        $title = self::escape($group->title);
        $url = null;
        if ($this->options->groupUrl !== null) {
            $url = $this->urls->trusted(($this->options->groupUrl)($group));
        }
        return $url !== null
            ? '<a class="mention mention--group" href="' . self::escape($url) . '" title="' . $title . '" data-group-id="' . $group->id . '">' . $label . '</a>'
            : '<span class="mention mention--group" title="' . $title . '" data-group-id="' . $group->id . '">' . $label . '</span>';
    }

    private function attachment(Node $node): string
    {
        $id = $node->attrInt('id');
        $ref = $this->options->attachment !== null ? ($this->options->attachment)($id) : null;
        if (!$ref instanceof AttachmentRef) {
            return '';
        }
        $url = $this->urls->trusted($ref->url);
        if ($url === null) {
            return self::escape($ref->filename);
        }
        $this->attachments[$id] = true;
        if ($this->linkDepth > 0) {
            return self::escape($ref->filename);
        }

        if ($ref->isImage && $this->options->allowImages && !$this->options->inline) {
            $thumbnail = ($ref->thumbnailUrl !== '' ? $this->urls->trusted($ref->thumbnailUrl) : null) ?? $url;
            $size = $ref->width > 0 && $ref->height > 0 ? ' width="' . $ref->width . '" height="' . $ref->height . '"' : '';
            $class = $ref->animated ? 'attachment attachment--image attachment--animated' : 'attachment attachment--image';
            return '<a href="' . self::escape($url) . '" class="' . $class . '">'
                . '<img src="' . self::escape($thumbnail) . '" alt="' . self::escape($ref->filename) . '" loading="lazy" decoding="async"' . $size . '>'
                . '</a>';
        }
        return '<a href="' . self::escape($url) . '" class="attachment attachment--file">' . self::escape($ref->filename) . '</a>';
    }

    private function rel(bool $internal): string
    {
        if ($internal) {
            return '';
        }
        return $this->options->nofollowLinks ? ' rel="nofollow ugc noopener"' : ' rel="noopener"';
    }
}
