<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

/**
 * Formatted text as a tree, whichever markup it came from: a tag with its
 * attributes and children (text and further tags). The root has no tag.
 */
final class MarkupNode
{
    /** @var list<MarkupNode|string> */
    public array $children = [];

    /**
     * @param array<string, string> $attributes lower-case names; "default" is the value after "="
     * @param string $source the opening tag as written, for tags that turn out to be text after all
     */
    public function __construct(
        public readonly ?string $tag = null,
        public readonly array $attributes = [],
        public readonly string $source = '',
    ) {
    }

    public function append(MarkupNode|string $child): void
    {
        if (is_string($child) && $child === '') {
            return;
        }
        $last = array_key_last($this->children);
        if (is_string($child) && $last !== null && is_string($this->children[$last])) {
            $this->children[$last] .= $child;
            return;
        }
        $this->children[] = $child;
    }

    /** The text inside, without any markup. */
    public function text(): string
    {
        $text = '';
        foreach ($this->children as $child) {
            $text .= is_string($child) ? $child : $child->text();
        }
        return $text;
    }

    public function attribute(string ...$names): string
    {
        foreach ($names as $name) {
            if (isset($this->attributes[$name]) && $this->attributes[$name] !== '') {
                return $this->attributes[$name];
            }
        }
        return '';
    }
}
