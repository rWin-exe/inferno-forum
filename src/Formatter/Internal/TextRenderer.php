<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

use Inferno\User\UserSummary;

/**
 * Renders the AST to readable plain text (search index, excerpts, e-mail).
 * Quotes are kept one level deep and prefixed with "> "; quotes inside
 * quotes are dropped.
 *
 * @internal
 */
final class TextRenderer
{
    /**
     * @param array<string, UserSummary> $mentions
     */
    public function __construct(private readonly array $mentions)
    {
    }

    public function render(Node $document): string
    {
        $text = $this->blocks($document, 0);
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /**
     * Plain text of an inline container (also used for image alt text).
     *
     * @param array<string, UserSummary> $mentions
     */
    public static function inlineText(Node $parent, array $mentions = []): string
    {
        $text = '';
        for ($child = $parent->firstChild; $child !== null; $child = $child->next) {
            $text .= match ($child->type) {
                NodeType::Text, NodeType::Code => $child->literal,
                NodeType::LineBreak => "\n",
                NodeType::Emoji => ':' . $child->literal . ':',
                NodeType::Mention => isset($mentions[mb_strtolower($child->attrString('name'))])
                    ? '@' . $mentions[mb_strtolower($child->attrString('name'))]->username
                    : $child->literal,
                NodeType::Attachment => '',
                default => self::inlineText($child, $mentions),
            };
        }
        return $text;
    }

    private function blocks(Node $parent, int $quoteDepth): string
    {
        $parts = [];
        for ($child = $parent->firstChild; $child !== null; $child = $child->next) {
            $text = $this->block($child, $quoteDepth);
            if (trim($text) !== '') {
                $parts[] = $text;
            }
        }
        return implode("\n\n", $parts);
    }

    private function block(Node $node, int $quoteDepth): string
    {
        return match ($node->type) {
            NodeType::Paragraph, NodeType::Heading => self::inlineText($node, $this->mentions),
            NodeType::BulletList, NodeType::OrderedList => $this->listText($node, $quoteDepth),
            NodeType::Blockquote => self::prefix($this->blocks($node, $quoteDepth), '> '),
            NodeType::CodeBlock => $node->literal,
            NodeType::Table => $this->tableText($node),
            NodeType::Quote => $this->quoteText($node, $quoteDepth),
            NodeType::Spoiler => trim($node->attrString('title') . "\n" . $this->blocks($node, $quoteDepth)),
            default => '',
        };
    }

    private function listText(Node $node, int $quoteDepth): string
    {
        $lines = [];
        $number = $node->attrInt('start', 1);
        for ($item = $node->firstChild; $item !== null; $item = $item->next) {
            $marker = $node->type === NodeType::OrderedList ? ($number++) . '. ' : '- ';
            if ($item->attrBool('task')) {
                $marker .= $item->attrBool('checked') ? '[x] ' : '[ ] ';
            }
            $body = [];
            for ($child = $item->firstChild; $child !== null; $child = $child->next) {
                $text = $this->block($child, $quoteDepth);
                if (trim($text) !== '') {
                    $body[] = $text;
                }
            }
            $lines[] = $marker . str_replace("\n", "\n  ", implode("\n", $body));
        }
        return implode("\n", $lines);
    }

    private function tableText(Node $node): string
    {
        $rows = [];
        for ($row = $node->firstChild; $row !== null; $row = $row->next) {
            $cells = [];
            for ($cell = $row->firstChild; $cell !== null; $cell = $cell->next) {
                $cells[] = trim(self::inlineText($cell, $this->mentions));
            }
            $rows[] = implode(' | ', $cells);
        }
        return implode("\n", $rows);
    }

    private function quoteText(Node $node, int $quoteDepth): string
    {
        if ($quoteDepth > 0) {
            return '';
        }
        $name = $node->attrString('name');
        $body = self::prefix($this->blocks($node, $quoteDepth + 1), '> ');
        return $name !== '' ? $name . ":\n" . $body : $body;
    }

    private static function prefix(string $text, string $prefix): string
    {
        return $text === '' ? '' : $prefix . str_replace("\n", "\n" . $prefix, $text);
    }
}
