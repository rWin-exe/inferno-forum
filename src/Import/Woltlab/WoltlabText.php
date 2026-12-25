<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** Something written in a forum of WoltLab's, and in which way. */
final readonly class WoltlabText
{
    public function __construct(
        public string $text,
        /** Whether it is HTML: what the editor writes since WoltLab Suite, or what some could write themselves before. */
        public bool $isHtml = false,
        /** Whether BBCode in it means something, as it did before WoltLab Suite. */
        public bool $hasCodes = true,
        /** Whether typed smilies showed as pictures. */
        public bool $hasSmilies = true,
    ) {
    }

    /** What the editor writes since WoltLab Suite: a smiley is a picture from the start, and one still typed was meant as text. */
    public static function edited(string $html): self
    {
        return new self($html, isHtml: true, hasCodes: false, hasSmilies: false);
    }
}
