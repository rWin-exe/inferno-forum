<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * AST node with linked-list children so that ranges of inline nodes can be
 * re-parented in O(1) while resolving emphasis and links.
 *
 * @internal
 */
final class Node
{
    public ?Node $parent = null;
    public ?Node $firstChild = null;
    public ?Node $lastChild = null;
    public ?Node $prev = null;
    public ?Node $next = null;

    /** True for text nodes that hold delimiter or bracket characters (never merged). */
    public bool $marker = false;

    /**
     * @param array<string, mixed> $attrs
     */
    public function __construct(
        public readonly NodeType $type,
        public string $literal = '',
        public array $attrs = [],
    ) {
    }

    public function appendChild(Node $child): void
    {
        $child->unlink();
        $child->parent = $this;
        if ($this->lastChild !== null) {
            $this->lastChild->next = $child;
            $child->prev = $this->lastChild;
            $this->lastChild = $child;
        } else {
            $this->firstChild = $child;
            $this->lastChild = $child;
        }
    }

    public function insertAfter(Node $sibling): void
    {
        $sibling->unlink();
        $sibling->next = $this->next;
        if ($sibling->next !== null) {
            $sibling->next->prev = $sibling;
        }
        $sibling->prev = $this;
        $this->next = $sibling;
        $sibling->parent = $this->parent;
        if ($sibling->next === null && $this->parent !== null) {
            $this->parent->lastChild = $sibling;
        }
    }

    public function insertBefore(Node $sibling): void
    {
        $sibling->unlink();
        $sibling->prev = $this->prev;
        if ($sibling->prev !== null) {
            $sibling->prev->next = $sibling;
        }
        $sibling->next = $this;
        $this->prev = $sibling;
        $sibling->parent = $this->parent;
        if ($sibling->prev === null && $this->parent !== null) {
            $this->parent->firstChild = $sibling;
        }
    }

    public function unlink(): void
    {
        if ($this->prev !== null) {
            $this->prev->next = $this->next;
        } elseif ($this->parent !== null) {
            $this->parent->firstChild = $this->next;
        }
        if ($this->next !== null) {
            $this->next->prev = $this->prev;
        } elseif ($this->parent !== null) {
            $this->parent->lastChild = $this->prev;
        }
        $this->parent = null;
        $this->prev = null;
        $this->next = null;
    }

    /**
     * Children as a list (safe to iterate while the tree is not modified).
     *
     * @return list<Node>
     */
    public function children(): array
    {
        $children = [];
        for ($child = $this->firstChild; $child !== null; $child = $child->next) {
            $children[] = $child;
        }
        return $children;
    }

    public function attrString(string $key, string $default = ''): string
    {
        $value = $this->attrs[$key] ?? null;
        return is_string($value) ? $value : (is_int($value) ? (string) $value : $default);
    }

    public function attrInt(string $key, int $default = 0): int
    {
        $value = $this->attrs[$key] ?? null;
        return is_int($value) ? $value : $default;
    }

    public function attrNullableInt(string $key): ?int
    {
        $value = $this->attrs[$key] ?? null;
        return is_int($value) ? $value : null;
    }

    public function attrNullableString(string $key): ?string
    {
        $value = $this->attrs[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    public function attrBool(string $key, bool $default = false): bool
    {
        $value = $this->attrs[$key] ?? null;
        return is_bool($value) ? $value : $default;
    }
}
