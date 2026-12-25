<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

use DOMElement;
use DOMNode;
use DOMText;

/**
 * Reads phpBB 3.2+ posts into a MarkupNode tree. phpBB stores them as the
 * XML of s9e/TextFormatter: "<t>" for plain text, "<r>" for formatted text,
 * with an element per BBCode and the code as written in <s>/<e> children.
 * Reading the elements (rather than the BBCode they came from) keeps text
 * such as an unmatched "[b]" exactly as it showed.
 */
final class S9eXmlParser
{
    public static function isXml(string $stored): bool
    {
        return preg_match('~^<([rt])>.*</\1>$~s', $stored) === 1;
    }

    public function parse(string $xml): MarkupNode
    {
        $root = new MarkupNode();
        $document = new \DOMDocument();
        if (!self::isXml($xml) || !@$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || $document->documentElement === null) {
            // Not what phpBB writes: keep the words, drop the tags.
            $root->append(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $root;
        }
        $this->children($document->documentElement, $root);
        return $root;
    }

    private function children(DOMNode $element, MarkupNode $into): void
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText) {
                $into->append($child->data);
                continue;
            }
            if (!$child instanceof DOMElement) {
                continue;
            }
            // Lower-case elements are s9e's own (case matters: <I> is italics, <i> ignored text):
            // <s>/<e> hold the tag as typed, <i> characters left out; a newline follows each <br/>.
            if (in_array($child->nodeName, ['s', 'e', 'i', 'br'], true)) {
                continue;
            }
            if ($child->nodeName === 'p') {
                $this->children($child, $into);
                $into->append("\n\n");
                continue;
            }
            $name = strtolower($child->nodeName);
            $attributes = [];
            foreach ($child->attributes ?? [] as $attribute) {
                $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
            }
            $node = new MarkupNode($child->nodeName === 'E' ? 'emoticon' : $name, $attributes);
            $this->children($child, $node);
            $into->append($node);
        }
    }
}
