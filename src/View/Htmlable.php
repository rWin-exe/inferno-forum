<?php

declare(strict_types=1);

namespace Inferno\View;

/**
 * Values that are already safe HTML. The template escaper passes them through
 * untouched; everything else is escaped. Only code that constructs markup
 * from escaped parts (the formatter, helpers) may produce these.
 */
interface Htmlable
{
    public function toHtml(): string;
}
